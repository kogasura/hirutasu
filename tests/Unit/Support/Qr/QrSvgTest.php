<?php

declare(strict_types=1);

use App\Support\Qr\QrSvg;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

// 札の QR の SVG（設計書 §6-1 O-4）。アプリは起こさない。読めるかのデコードは見ない（そのための依存を足さない）。

const QR_SVG_URL = 'https://hirutasu.example.test/g/AbCdEfGhIjKlMnOpQrStUvWxYz012345';

/** 本番の URL の長さの札（https://hirutasu.web7.tokyo/g/ ＋ 16 字＝46 字） */
const QR_SVG_URL_16 = 'https://hirutasu.web7.tokyo/g/abcdefghijkmnpqr';

/** SVG のマスの数（一辺）。viewBox の一辺を、マスの大きさ（scale）で割り、余白の 2 つ分を引く */
function qrSvgModules(string $svg): int
{
    expect(preg_match('#<g transform="scale\(([0-9.]+)\)">#', $svg, $m))->toBe(1);

    return (int) round(QrSvg::SIZE / (float) $m[1]) - 2 * QrSvg::MARGIN;
}

/**
 * SVG の要素ごとの属性の名前（要素の名前 => 属性の名前の一覧）。
 *
 * @return array<string, list<string>>
 */
function qrSvgAttributes(string $svg): array
{
    $doc = new DOMDocument;
    expect($doc->loadXML($svg, LIBXML_NONET))->toBeTrue();

    $found = [];
    foreach ($doc->getElementsByTagName('*') as $element) {
        foreach ($element->attributes ?? [] as $attribute) {
            $found[$element->localName][] = $attribute->name;
        }
        $found[$element->localName] ??= [];
    }

    return array_map(fn (array $names): array => array_values(array_unique($names)), $found);
}

it('URL から、XML 宣言の無い svg 要素の字を返す', function (): void {
    $svg = QrSvg::render(QR_SVG_URL);

    expect($svg)->toStartWith('<svg ')
        ->and($svg)->toEndWith('</svg>')
        ->and($svg)->not->toContain('<?xml')
        ->and($svg)->toContain('viewBox="0 0 '.QrSvg::SIZE.' '.QrSvg::SIZE.'"')
        // マスを描いた path がある
        ->and($svg)->toMatch('#<path [^>]*d="M[^"]+"[^>]*/>#');
});

it('同じ URL なら同じ SVG、違う URL なら違う SVG（URL を入れて作っている）', function (): void {
    $other = 'https://hirutasu.example.test/g/ZyXwVuTsRqPoNmLkJiHgFeDcBa543210';

    expect(QrSvg::render(QR_SVG_URL))->toBe(QrSvg::render(QR_SVG_URL))
        ->and(QrSvg::render($other))->not->toBe(QrSvg::render(QR_SVG_URL));
});

it('要素は svg・rect・g・path だけで、属性は表示の物だけ（style・script・外の参照が無い）', function (): void {
    $svg = QrSvg::render(QR_SVG_URL);
    $attributes = qrSvgAttributes($svg);

    expect(array_keys($attributes))->each->toBeIn(['svg', 'rect', 'g', 'path'])
        ->and($attributes['svg'])->each->toBeIn(['version', 'width', 'height', 'viewBox'])
        ->and($attributes['rect'] ?? [])->each->toBeIn(['x', 'y', 'width', 'height', 'fill'])
        ->and($attributes['g'] ?? [])->each->toBeIn(['transform'])
        ->and($attributes['path'])->each->toBeIn(['fill-rule', 'd', 'fill'])
        ->and($svg)->not->toContain('style')
        ->and($svg)->not->toContain('script')
        ->and($svg)->not->toContain('href')
        ->and($svg)->not->toContain('url(')
        // URL の字は SVG に入らない（マスの形にだけなる）
        ->and($svg)->not->toContain('hirutasu.example.test');
});

it('色は黒と白だけ（灰にしない・透かさない）', function (): void {
    preg_match_all('#fill="([^"]*)"#', QrSvg::render(QR_SVG_URL), $m);

    expect(array_values(array_unique($m[1])))->each->toBeIn(['#000000', '#ffffff'])
        ->and(QrSvg::render(QR_SVG_URL))->not->toContain('opacity');
});

it('誤り訂正は Q で作る（docs/plan/url-design.md §3 の H）', function (): void {
    $xml = (new Writer(new ImageRenderer(new RendererStyle(QrSvg::SIZE, QrSvg::MARGIN), new SvgImageBackEnd)))
        ->writeString(QR_SVG_URL_16, Encoder::DEFAULT_BYTE_MODE_ENCODING, ErrorCorrectionLevel::Q());

    expect(QrSvg::render(QR_SVG_URL_16))->toBe(trim(substr($xml, (int) strpos($xml, '<svg'))));
});

it('16 字のトークンの本番の URL は、Q でも 4 型（33 マス）のまま', function (): void {
    expect(qrSvgModules(QrSvg::render(QR_SVG_URL_16)))->toBe(33)
        ->and(Encoder::encode(QR_SVG_URL_16, ErrorCorrectionLevel::Q(), Encoder::DEFAULT_BYTE_MODE_ENCODING)->getVersion()->getVersionNumber())->toBe(4)
        // 前の 32 字のトークンの URL を Q にすると 6 型（41 マス）に上がり、マスが細かくなる（16 字にした理由）
        ->and(qrSvgModules(QrSvg::render('https://hirutasu.web7.tokyo/g/AbCdEfGhIjKlMnOpQrStUvWxYz012345')))->toBe(41);
});

it('空の URL は断る', function (): void {
    QrSvg::render('');
})->throws(InvalidArgumentException::class);
