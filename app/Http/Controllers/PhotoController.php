<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Kitchen\MenuPhotoServer;
use Illuminate\Http\Response;

/**
 * 品目の写真の配信（設計書 §9-9・P-12）。公開の組で、ログインも店の文脈も見ない。
 * publicKey（24 バイトの乱数・32 字）だけで引く。無い・止めた写真・消した品目・止めた店は、どれも同じ 404。
 * 店が替えると publicKey が替わるので、古い URL はすぐ 404 になる。止めたときにも早く効くよう、ブラウザに残す時間は短くする。
 * 一覧に出す小さい写真（small）だけは長く残す。止めた写真は一覧が URL を出さないので、残っていても画面には出ない。
 */
final class PhotoController extends Controller
{
    /** publicKey の形（Tokens::generate の base64url の 32 字） */
    private const string KEY_PATTERN = '/\A[A-Za-z0-9_-]{32}\z/';

    /** ブラウザに残す秒数 */
    private const int MAX_AGE = 300;

    /** 小さい写真をブラウザに残す秒数（1 年） */
    private const int SMALL_MAX_AGE = 31536000;

    public function show(string $token, MenuPhotoServer $photos): Response
    {
        return self::jpeg(self::isKey($token) ? $photos->servable($token) : null, 'public, max-age='.self::MAX_AGE);
    }

    public function small(string $token, MenuPhotoServer $photos): Response
    {
        return self::jpeg(self::isKey($token) ? $photos->servableSmall($token) : null, 'public, max-age='.self::SMALL_MAX_AGE.', immutable');
    }

    private static function isKey(string $token): bool
    {
        return preg_match(self::KEY_PATTERN, $token) === 1;
    }

    private static function jpeg(?string $jpeg, string $cacheControl): Response
    {
        if ($jpeg === null) {
            abort(404);
        }

        return response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) strlen($jpeg),
            'Cache-Control' => $cacheControl,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
