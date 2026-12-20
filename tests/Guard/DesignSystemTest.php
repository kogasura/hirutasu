<?php

declare(strict_types=1);

/*
| デザインシステムの決まり（設計書 §13・見本 docs/handover/ref/kitchen-mockup/shared.css）を、ファイルを読んで確かめる。
| アプリも DB も起こさない。見る所: 画面の CSS（public/css/base.css・components.css・screens.css）と運営者の骨の CSS（public/css/ops.css）・
| public/css/fonts.css・public/.htaccess・public の下の物。
| 注釈は決まりを説明する字が入るので、外してから見る。
*/

function designRoot(): string
{
    return dirname(__DIR__, 2);
}

/** 画面の CSS（screenCss）と運営者の骨の CSS（ops.css・運営者の画面でだけ読む）の中身（注釈を外した物） */
function designCss(): string
{
    $ops = (string) file_get_contents(designRoot().'/public/css/ops.css');

    return (string) preg_replace('#/\*.*?\*/#s', '', screenCss()."\n".$ops);
}

/**
 * :root のカスタムプロパティ（-- を除いた名前 → 値）。
 *
 * @return array<string, string>
 */
function designTokens(): array
{
    preg_match('/:root\s*\{(.*?)\n\}/s', designCss(), $root);
    preg_match_all('/--([\w-]+)\s*:\s*([^;]+);/', $root[1] ?? '', $definitions, PREG_SET_ORDER);

    $tokens = [];

    foreach ($definitions as $definition) {
        $tokens[$definition[1]] = trim($definition[2]);
    }

    return $tokens;
}

/**
 * セレクタがちょうど同じ規則の中身（宣言の並び）。無ければ空。
 */
function designRule(string $selector): string
{
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', designCss(), $rules, PREG_SET_ORDER);

    foreach ($rules as $rule) {
        $selectors = array_map(trim(...), explode(',', $rule[1]));

        if (in_array($selector, $selectors, true)) {
            return trim($rule[2]);
        }
    }

    return '';
}

/**
 * #rrggbb の 2 つの色の比（WCAG 2 の相対輝度の比）。
 */
function designContrast(string $a, string $b): float
{
    $luminance = function (string $hex): float {
        $channels = array_map(
            function (string $pair): float {
                $c = hexdec($pair) / 255;

                return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            },
            str_split(ltrim($hex, '#'), 2),
        );

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    };

    [$light, $dark] = [max($luminance($a), $luminance($b)), min($luminance($a), $luminance($b))];

    return ($light + 0.05) / ($dark + 0.05);
}

describe('トークン', function (): void {
    it('字の役割の段は、大きさと行間を組で持ち、見本で使う大きさだけを指す', function (): void {
        $tokens = designTokens();

        foreach (['display', 'title', 'h1', 'h2', 'body', 'label', 'small'] as $role) {
            expect($tokens)->toHaveKey("t-{$role}")
                ->and($tokens)->toHaveKey("lh-{$role}");

            preg_match('/\Avar\(--(fs-\d+)\)\z/', $tokens["t-{$role}"], $size);
            expect($size)->not->toBe([], "--t-{$role} は --fs-… を指す")
                ->and($tokens)->toHaveKey($size[1]);
        }

        // 見本で使っていない 45px は持たない。14px より小さい字を持たない
        expect($tokens)->not->toHaveKey('fs-45');

        foreach ($tokens as $name => $value) {
            if (str_starts_with($name, 'fs-')) {
                expect((int) $value)->toBeGreaterThanOrEqual(14);
            }
        }
    });

    it('z-index は段のトークンからだけ取る', function (): void {
        $tokens = designTokens();
        expect($tokens['z-raise'] ?? null)->toBe('1')
            ->and($tokens['z-tip'] ?? null)->toBe('2');

        preg_match_all('/z-index\s*:\s*([^;}]+)/', designCss(), $uses);
        expect($uses[1])->not->toBe([]);

        foreach ($uses[1] as $value) {
            expect(trim($value))->toMatch('/\Avar\(--z-[\w-]+\)\z/');
        }
    });

    it('角 4px は --r-sm で取り、そのまま 4px を書かない', function (): void {
        expect(designTokens()['r-sm'] ?? null)->toBe('4px')
            ->and(designCss())->not->toMatch('/border-radius\s*:\s*4px/');
    });

    it('注意の色（黄・橙）を持たない。黄はフォーカスの 1 か所だけで使う', function (): void {
        $css = designCss();

        expect(array_keys(designTokens()))->each->not->toMatch('/orange|amber|warn|caution|attention/')
            ->and(substr_count($css, 'var(--yellow-300)'))->toBe(1)
            ->and(designTokens()['focus-ring'] ?? '')->toContain('var(--yellow-300)');
    });

    it('知らせの形は notice・notice--alert・notice--quiet だけ', function (): void {
        preg_match_all('/\.notice--([\w-]+)/', designCss(), $modifiers);

        expect(array_values(array_unique($modifiers[1])))->toBe(['alert', 'quiet']);
    });
});

describe('フォーカス', function (): void {
    it('黒 4px＋黄 2px を --focus-ring の 1 つで描く', function (): void {
        expect(designTokens()['focus-ring'] ?? null)->toBe('0 0 0 2px var(--yellow-300), 0 0 0 6px var(--black)');

        $rule = designRule(':focus-visible');
        expect($rule)->toContain('box-shadow: var(--focus-ring)')
            ->and($rule)->toContain('outline: 4px solid transparent');

        // 切り替えの丸も同じ規則で描く。ほかの所で黒と黄の枠を書き直さない
        expect(designRule('.toggle:has(input:focus-visible) .track'))->toBe($rule)
            ->and(designCss())->not->toMatch('/outline\s*:\s*\d+px\s+solid\s+var\(--black\)/');
    });
});

describe('灰の字を作らない', function (): void {
    it('入れる例の字と押せない欄の字も --gray-900（--text-1）にする', function (): void {
        expect(designTokens()['text-1'] ?? null)->toBe('var(--gray-900)')
            ->and(designRule('.input::placeholder'))->toContain('color: var(--text-1)')
            ->and(designRule('.input::placeholder'))->toContain('opacity: 1')
            ->and(designRule('.input:disabled'))->toContain('color: var(--text-1)')
            ->and(designRule('.input:disabled'))->toContain('-webkit-text-fill-color: var(--text-1)')
            ->and(designRule('.input:disabled'))->toContain('opacity: 1');
    });
});

describe('状態の点', function (): void {
    it('札の付かない点は gray-600 で、地の上で 3:1 を越える', function (): void {
        $tokens = designTokens();

        expect(designRule('.state::before'))->toContain('background: var(--gray-600)')
            ->and(designContrast($tokens['gray-600'], $tokens['bg']))->toBeGreaterThan(3.0)
            ->and(designContrast($tokens['gray-600'], $tokens['white']))->toBeGreaterThan(3.0);
    });

    it('前の gray-420 では 3:1 に届かない（この直しが要る訳）', function (): void {
        $tokens = designTokens();

        expect(designContrast($tokens['gray-420'], $tokens['bg']))->toBeLessThan(3.0);
    });
});

describe('ボタンの形', function (): void {
    it('送っている間（btn--busy）は押せない（灰）の形と別にし、塗りを替えない', function (): void {
        $disabled = '.btn--fill[aria-disabled="true"]';

        expect(designRule($disabled))->toContain('background: var(--gray-100)')
            ->and(designRule($disabled))->not->toContain('busy')
            ->and(designRule('.btn--fill.btn--busy'))->toBe('background: var(--key-900);')
            ->and(designRule('.btn--fill.btn--busy:hover'))->toBe('background: var(--key-900);')
            ->and(designRule('.btn--busy'))->not->toContain('gray');
    });

    it('2 回押す操作の 1 回目（btn--armed）は内側の太い枠で形を替え、大きさを変えない', function (): void {
        $armed = designRule('.btn--armed');

        expect($armed)->toContain('box-shadow: inset 0 0 0 3px currentColor')
            ->and($armed)->not->toMatch('/(?<![\w-])(border|width|height|padding)\s*:/')
            ->and(designRule('.btn--armed:focus-visible'))->toBe('box-shadow: var(--focus-ring), inset 0 0 0 3px currentColor;');
    });

    it('替わる字を重ねて置き、幅を取る字は見せない', function (): void {
        expect(designRule('.btn__label'))->toBe('display: inline-grid;')
            ->and(designRule('.btn__label > *'))->toContain('grid-area: 1 / 1')
            ->and(designRule('.btn__sizer'))->toBe('visibility: hidden;');
    });
});

describe('ⓘ（x-tip）', function (): void {
    it('details の印を消し、中身を ⓘ の下に重ねて開く', function (): void {
        expect(designRule('.tip > summary'))->toBe('list-style: none;')
            ->and(designRule('.tip > summary::-webkit-details-marker'))->toBe('display: none;')
            ->and(designRule('.tip > .tip-box'))->toContain('position: absolute')
            ->and(designRule('.tip > .tip-box'))->toContain('z-index: var(--z-tip)');
    });
});

describe('アイコン', function (): void {
    it('見える線の太さを 24 でも 20 でも 1.75 にそろえる', function (): void {
        preg_match('/stroke-width:\s*([\d.]+)/', designRule('.ico'), $base);
        preg_match('/stroke-width:\s*([\d.]+)/', designRule('.ico--sm'), $small);
        preg_match('/width:\s*(\d+)px/', designRule('.ico--sm'), $smallSize);

        expect((float) $base[1])->toBe(1.75)
            ->and(round((float) $small[1] * (int) $smallSize[1] / 24, 4))->toBe(1.75);
    });
});

describe('置き場と持たせ方', function (): void {
    it('.htaccess は /css・/js・/fonts の物に 1 年の immutable を付ける（mod_headers の中）', function (): void {
        $htaccess = (string) file_get_contents(designRoot().'/public/.htaccess');

        expect($htaccess)->toMatch(
            '#<IfModule mod_headers\.c>\s*<FilesMatch "\\\\\.\(css\|js\|woff2\)\$">\s*'
            .'Header set Cache-Control "public, max-age=31536000, immutable"\s*</FilesMatch>\s*</IfModule>#'
        );
    });

    it('public の .css・.js・.woff2 は /css・/js・/fonts の下だけに置く（immutable が外へ広がらない）', function (): void {
        $root = designRoot().'/public';
        $found = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            if (in_array($file->getExtension(), ['css', 'js', 'woff2'], true)) {
                $found[] = explode('/', substr($file->getPathname(), strlen($root) + 1))[0];
            }
        }

        expect($found)->not->toBe([])
            ->and(array_values(array_unique($found)))->each->toBeIn(['css', 'js', 'fonts']);
    });

    it('fonts.css の字の URL には全部 ?v= が付く（差し替えたら版を替えて切り替える）', function (): void {
        $fonts = (string) file_get_contents(designRoot().'/public/css/fonts.css');
        preg_match_all('/url\(([^)]+)\)/', $fonts, $urls);

        expect($urls[1])->not->toBe([])
            ->and($urls[1])->each->toMatch('#\A/fonts/[\w/.-]+\.woff2\?v=[\w.]+\z#');
    });
});
