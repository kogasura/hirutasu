<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen\Concerns;

use App\Services\Kitchen\MenuPhotos;
use App\Support\Images\JpegReencoder;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * 品目の写真（photo）の検査（設計書 §6-2 K-5・K-7）。写真を上げる口（MenuPhotoRequest）と弁当を足す口（MenuItemRequest）で共にする。
 * 1 枚・JPEG だけ（名乗りでなく中身で見る）・1MB まで・縦横とも 4096px まで（GD で読むメモリの上限）。
 * 長い辺 1200px への縮めと EXIF を落とすのは、サーバーで作り直すとき（JpegReencoder）。
 *
 * @phpstan-require-extends FormRequest
 */
trait ChecksMenuPhoto
{
    /**
     * photo の規則。$presence は 'required' か 'nullable'。
     *
     * @param  'required'|'nullable'  $presence
     * @return list<mixed>
     */
    private static function photoRules(string $presence): array
    {
        // 前の規則で落ちたら後ろを見ない（JPEG でない物の寸法を読まない）。max は KB で書く
        return ['bail', $presence, 'file', 'mimetypes:image/jpeg', 'max:'.intdiv(JpegReencoder::MAX_BYTES, 1024), self::photoDimensions(...)];
    }

    /**
     * @return array<string, string>
     */
    private static function photoMessages(): array
    {
        return [
            'photo.required' => '写真を選んでください',
            'photo.file' => '写真を選んでください',
            'photo.uploaded' => '写真を送れませんでした。1MB までの JPEG にしてください',
            'photo.mimetypes' => '写真は JPEG にしてください',
            'photo.max' => '写真は 1MB までにしてください',
        ];
    }

    /**
     * 寸法の上限（縦横とも 4096px）。寸法を読めない（JPEG の頭だけの壊れたファイルなど）なら、読めない写真として断る。
     *
     * @param  Closure(string): mixed  $fail
     */
    private static function photoDimensions(string $attribute, mixed $value, Closure $fail): void
    {
        $size = $value instanceof UploadedFile ? @getimagesize($value->getPathname()) : false;

        if ($size === false) {
            $fail(MenuPhotos::UNREADABLE);

            return;
        }

        if ($size[0] > JpegReencoder::MAX_SOURCE_EDGE || $size[1] > JpegReencoder::MAX_SOURCE_EDGE) {
            $fail('写真は縦と横を '.JpegReencoder::MAX_SOURCE_EDGE.'px までにしてください');
        }
    }

    /**
     * 送られた写真の中身（作り直す前）。送られていなければ null。検証を通った後に呼ぶ。
     */
    private function sentPhoto(): ?string
    {
        $file = $this->file('photo');

        return $file instanceof UploadedFile ? (string) $file->get() : null;
    }
}
