<?php

declare(strict_types=1);

namespace App\Support\Images;

use GdImage;

/**
 * 品目の写真をサーバーで作り直す（設計書 §6-2 K-7・§9-9・§14）。
 * 送られた JPEG を GD で画素まで読み、新しい JPEG に書き出す。EXIF（撮影の位置など）・コメント・後ろに付けたデータは残らない。
 * 長い辺が 1200px を越えていれば、縦と横の比を保って 1200px に縮める。
 * 書き出した JPEG が 1MB を越えるときは、質を下げて書き直す。どの質でも越えれば null。
 * JPEG でない・壊れている・寸法が上限を越えるときも null（読めない写真）。
 * EXIF の向き（Orientation）は読まない（PHP の exif の拡張が無い）。ブラウザで縮めたときは、canvas が向きを直してから書く。
 */
final class JpegReencoder
{
    /** 長い辺の上限（px） */
    public const int LONG_EDGE = 1200;

    /** 読む寸法の上限（px）。GD は画素を全部メモリに置くので、縦横とも 4096 まで（約 64MB） */
    public const int MAX_SOURCE_EDGE = 4096;

    /** 書き出しの上限（byte）。menu_item_images の CHECK と同じ 1MB */
    public const int MAX_BYTES = 1048576;

    /** 一覧に出す小さい写真の一辺（px）。枠は 72px までなので、画素の細かいスマホ（3 倍）に足りる */
    public const int SMALL_EDGE = 216;

    /** 小さい写真の書き出しの質 */
    private const int SMALL_QUALITY = 75;

    /** 書き出しの質。上から順に試す */
    private const array QUALITIES = [85, 70, 55];

    /**
     * 作り直した JPEG の中身。読めなければ null。
     */
    public function reencode(string $bytes): ?string
    {
        $source = self::decode($bytes);

        if ($source === null) {
            return null;
        }

        $image = self::fit($source);

        if ($image === null) {
            return null;
        }

        foreach (self::QUALITIES as $quality) {
            $jpeg = self::encode($image, $quality);

            if ($jpeg !== null && strlen($jpeg) <= self::MAX_BYTES) {
                return $jpeg;
            }
        }

        return null;
    }

    /**
     * 一覧に出す小さい写真（真ん中を正方形に切り抜いた SMALL_EDGE px の JPEG）。読めなければ null。
     * 切り抜き方は画面の枠（object-fit: cover）と同じ。もとの短い辺が SMALL_EDGE より小さければ、広げずにその大きさにする。
     */
    public function small(string $bytes): ?string
    {
        $source = self::decode($bytes);

        if ($source === null) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $short = min($width, $height);
        $edge = min($short, self::SMALL_EDGE);
        $small = imagecreatetruecolor($edge, $edge);

        if ($small === false) {
            return null;
        }

        imagecopyresampled($small, $source, 0, 0, intdiv($width - $short, 2), intdiv($height - $short, 2), $edge, $edge, $short, $short);

        return self::encode($small, self::SMALL_QUALITY);
    }

    /**
     * JPEG のときだけ、寸法を見てから画素まで読む。名乗りでなく中身の頭（getimagesizefromstring）で見る。
     */
    private static function decode(string $bytes): ?GdImage
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false || $info[2] !== IMAGETYPE_JPEG) {
            return null;
        }

        [$width, $height] = $info;

        if ($width < 1 || $height < 1 || $width > self::MAX_SOURCE_EDGE || $height > self::MAX_SOURCE_EDGE) {
            return null;
        }

        // 壊れた JPEG で GD が出す警告は、読めない写真として null にする
        $image = @imagecreatefromstring($bytes);

        return $image instanceof GdImage ? $image : null;
    }

    /**
     * 長い辺を 1200px に収める。収まっていれば、そのまま返す。縮められなければ null。
     */
    private static function fit(GdImage $source): ?GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $long = max($width, $height);

        if ($long <= self::LONG_EDGE) {
            return $source;
        }

        $newWidth = max(1, (int) round($width * self::LONG_EDGE / $long));
        $newHeight = max(1, (int) round($height * self::LONG_EDGE / $long));
        $resized = imagecreatetruecolor($newWidth, $newHeight);

        if ($resized === false) {
            return null;
        }

        imagecopyresampled($resized, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $resized;
    }

    private static function encode(GdImage $image, int $quality): ?string
    {
        ob_start();
        $ok = imagejpeg($image, null, $quality);
        $jpeg = (string) ob_get_clean();

        return $ok && $jpeg !== '' ? $jpeg : null;
    }
}
