<?php

declare(strict_types=1);

namespace App\Services\Guest;

use App\Models\Kitchen;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Ops\KitchenDirectory;
use App\Support\Crypto\Tokens;
use App\Support\Database\UnscopedAccess;
use Carbon\CarbonImmutable;

/**
 * QR のトークンから、注文者の入口（G-01）の現場・店・売り手の版を引く（設計書 §11-1・§11-2 の 3・M3 の計画 PR-7a）。
 * トークンは DB に置かず、Tokens::hash の値で site_qrs を引く。以後はその行の site_id・kitchen_id で絞る。
 * トークンの形は 2 つ（docs/plan/url-design.md §3 の H）:
 * - 今出す 16 字（Tokens::generateQr・小文字と数字）。スマホが頭を大文字にするので、小文字にそろえてから引く。
 * - 16 字にする前に出した 32 字（Tokens::generate の base64url）。大小を区別するので、そのまま引く（出した札を刷り直さずに使える）。
 * 次のどれでも null（呼ぶ側は理由を出し分けず、同じ 404 にする・D-42）:
 * - トークンの形が（どちらにも）合わない・知らないトークン
 * - 止めた QR（token_hash が NULL なので引けない）
 * - 止めた現場（stopped_at がある）
 * - 店が掲載中でない（KitchenDirectory::isPublished・消した店は SoftDeletes の既定の scope で外れる・計画 A-15）
 * - 今効いている売り手の版が無い（orders.seller_id が NOT NULL のため・計画 A-3）
 */
#[UnscopedAccess(reason: '公開の経路は店の文脈を張らず、QR のトークンのハッシュで引く（§11-2 の 3）')]
final class GuestAccess
{
    /** 今の QR のトークンの形（Tokens::generateQr の 16 字・小文字にそろえた後に見る） */
    private const string QR_TOKEN_PATTERN = '/\A[a-km-np-z2-9]{16}\z/';

    /** 16 字にする前に出した QR のトークンの形（Tokens::generate の base64url の 32 字） */
    private const string LEGACY_TOKEN_PATTERN = '/\A[A-Za-z0-9_-]{32}\z/';

    public function __construct(private readonly Tokens $tokens) {}

    /**
     * 入口を開けるときの QR・現場・店・売り手の版。開けなければ null。
     *
     * @return array{qr: SiteQr, site: Site, kitchen: Kitchen, seller: Seller}|null
     */
    public function find(#[\SensitiveParameter] string $token, CarbonImmutable $now): ?array
    {
        $lookup = self::lookupToken($token);

        if ($lookup === null) {
            return null;
        }

        $qr = SiteQr::query()->where('token_hash', $this->tokens->hash($lookup))->first();

        if ($qr === null) {
            return null;
        }

        $site = Site::query()->whereKey($qr->site_id)->whereNull('stopped_at')->first();
        $kitchen = Kitchen::query()->whereKey($qr->kitchen_id)->first();

        if ($site === null || $kitchen === null || ! KitchenDirectory::isPublished($kitchen)) {
            return null;
        }

        $seller = Seller::current($now);

        if ($seller === null) {
            return null;
        }

        return ['qr' => $qr, 'site' => $site, 'kitchen' => $kitchen, 'seller' => $seller];
    }

    /**
     * ハッシュにする字。16 字の形は小文字にそろえ、前の 32 字の形はそのまま。どちらの形でもなければ null。
     */
    private static function lookupToken(#[\SensitiveParameter] string $token): ?string
    {
        $lowered = strtolower($token);

        if (preg_match(self::QR_TOKEN_PATTERN, $lowered) === 1) {
            return $lowered;
        }

        return preg_match(self::LEGACY_TOKEN_PATTERN, $token) === 1 ? $token : null;
    }
}
