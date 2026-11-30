<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Kitchen\MenuPhotoServer;
use Illuminate\Http\Response;

/**
 * 品目の写真の配信（設計書 §9-9・P-12）。公開の組で、ログインも店の文脈も見ない。
 * publicKey（24 バイトの乱数・32 字）だけで引く。無い・止めた写真・消した品目・止めた店は、どれも同じ 404。
 * 店が替えると publicKey が替わるので、古い URL はすぐ 404 になる。止めたときにも早く効くよう、ブラウザに残す時間は短くする。
 */
final class PhotoController extends Controller
{
    /** publicKey の形（Tokens::generate の base64url の 32 字） */
    private const string KEY_PATTERN = '/\A[A-Za-z0-9_-]{32}\z/';

    /** ブラウザに残す秒数 */
    private const int MAX_AGE = 300;

    public function show(string $token, MenuPhotoServer $photos): Response
    {
        $jpeg = preg_match(self::KEY_PATTERN, $token) === 1 ? $photos->servable($token) : null;

        if ($jpeg === null) {
            abort(404);
        }

        return response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) strlen($jpeg),
            'Cache-Control' => 'public, max-age='.self::MAX_AGE,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
