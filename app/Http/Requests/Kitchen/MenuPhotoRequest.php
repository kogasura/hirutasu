<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Services\Kitchen\MenuPhotos;
use App\Support\Images\JpegReencoder;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use LogicException;

/**
 * 品目の写真を上げる・替える入力（設計書 §6-2 K-7）。
 * 1 枚・JPEG だけ（名乗りでなく中身で見る）・1MB まで・縦横とも 4096px まで（GD で読むメモリの上限）。
 * 長い辺 1200px への縮めと EXIF を落とすのは、サーバーで作り直すとき（JpegReencoder）。
 * 品目は route の引数で受け、店の文脈で引き直す。店の id は受けない（§11-1）。
 */
final class MenuPhotoRequest extends FormRequest
{
    /** 1MB（キロバイトで書く・Laravel の max は KB） */
    private const int MAX_KB = JpegReencoder::MAX_BYTES / 1024;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // 前の規則で落ちたら後ろを見ない（JPEG でない物の寸法を読まない）
            'photo' => ['bail', 'required', 'file', 'mimetypes:image/jpeg', 'max:'.self::MAX_KB, self::dimensions(...)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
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
    private static function dimensions(string $attribute, mixed $value, Closure $fail): void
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
     * 送られた写真の中身（作り直す前）。
     */
    public function photoBytes(): string
    {
        $file = $this->file('photo');

        if (! $file instanceof UploadedFile) {
            throw new LogicException('検証を通った後に呼んでください。');
        }

        return (string) $file->get();
    }
}
