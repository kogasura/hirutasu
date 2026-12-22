<?php

declare(strict_types=1);

namespace App\Support\Qr;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use InvalidArgumentException;
use RuntimeException;

/**
 * URL を QR の SVG の字にする（設計書 §6-1 O-4・§8）。札（ops/sites/card）と現場の詳細（ops/sites/partials/qrs・D-90）に、インラインの svg 要素として埋める。
 * 純粋なクラス（DB も Facade も使わない）。ファイルに書かない・キャッシュしない（URL のトークンを残さない）。
 * 誤り訂正は Q（札の汚れに強く・16 字のトークンの URL なら 4 型のまま・docs/plan/url-design.md §3 の H）。
 * 余白は 4 マス（QR の決まりの静かな所）。色は黒と白の 2 色だけ。
 * 出す SVG は svg・rect・g・path の要素と、表示の属性（fill・transform・d など）だけ。
 * style 属性・script・外の参照（href）を持たないので、CSP（style-src・img-src 'self'）に当たらない。
 * 刷る大きさは CSS（public/css/print.css）で決める。SIZE は画面での既定の大きさ（ベクトルなので刷っても粗くならない）。
 */
final class QrSvg
{
    /** SVG の一辺（余白を含む・viewBox の単位） */
    public const int SIZE = 360;

    /** 余白（マスの数） */
    public const int MARGIN = 4;

    public static function render(string $url): string
    {
        if ($url === '') {
            throw new InvalidArgumentException('QR にする URL が空です。');
        }

        $writer = new Writer(new ImageRenderer(new RendererStyle(self::SIZE, self::MARGIN), new SvgImageBackEnd));
        $xml = $writer->writeString($url, Encoder::DEFAULT_BYTE_MODE_ENCODING, ErrorCorrectionLevel::Q());

        // 先頭の XML 宣言を外して、HTML の中に置ける svg 要素だけにする
        $start = strpos($xml, '<svg');
        $svg = $start === false ? '' : trim(substr($xml, $start));

        if (! str_starts_with($svg, '<svg ') || ! str_ends_with($svg, '</svg>')) {
            throw new RuntimeException('QR の SVG を作れませんでした。');
        }

        return $svg;
    }
}
