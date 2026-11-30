<?php

declare(strict_types=1);

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Models\Seller;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;

/**
 * 特商法の表記（/g/legal）とプライバシー（/g/privacy）（設計書 §6-3 G-7・§9-10・§13-2）。ログインを見ない。
 * HIRUTASU_LAUNCHED で出し分ける（M3 の計画 A-8）。
 * - false（トライアル・M5）: 表記は「試験中のため、販売はしていません」だけ。プライバシーは屋号と連絡先のメールだけを出し、
 *   氏名と住所は「お求めに応じて遅滞なく回答します」（D-32）。
 * - true（M6〜）: 今の売り手の版（sellers）から組む。文は仮（M6 の前に専門家の答えで直す）。
 * 売り手の版が無いときも 200 で出す。屋号は定数にし、版から出す行（メールなど）は出さない。
 */
final class LegalController extends Controller
{
    /** 売り手の版が無いときの屋号 */
    private const string TRADE_NAME = '昼タス';

    public function legal(): View
    {
        return view('g.legal', self::data());
    }

    public function privacy(): View
    {
        return view('g.privacy', self::data());
    }

    /**
     * @return array{launched: bool, seller: Seller|null, tradeName: string}
     */
    private static function data(): array
    {
        $seller = Seller::current(CarbonImmutable::now('UTC'));

        return [
            'launched' => config('hirutasu.launched') === true,
            'seller' => $seller,
            'tradeName' => $seller !== null ? $seller->trade_name : self::TRADE_NAME,
        ];
    }
}
