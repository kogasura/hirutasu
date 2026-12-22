<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Geo\Prefecture;
use App\Domain\Text\JpText;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * 運営者の一覧（現場・店）の絞り込みとページ送りの共通の決まり。
 * 絞り込みは DB の側で行い、絞った後の数でページを送る。
 * 入力の知らない値（配列・選べない値・長すぎる字・正しくない UTF-8・変な page）は、断らずに無いのと同じに扱う。
 */
final class ListSearch
{
    /** 1 ページの数 */
    public const int PER_PAGE = 20;

    /** 絞り込みの字の上限。超えた値は無いのと同じに扱う */
    private const int TEXT_MAX = 255;

    /**
     * 絞り込みの字（部分一致で探す字）。前後の空白を落とす。字でない・長すぎる・正しくない UTF-8 の値は空（条件なし）。
     */
    public static function text(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $value = JpText::trim($value);

        return mb_strlen($value) <= self::TEXT_MAX ? $value : '';
    }

    /**
     * 選ぶ値。選べる値のどれでもなければ空（条件なし）。
     *
     * @param  list<string>  $allowed
     */
    public static function choice(mixed $value, array $allowed): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : '';
    }

    /**
     * 列の値に字が含まれる物に絞る（LIKE・% と _ と \ は字のまま比べる。大小は列の照合順序に従う）。字が空なら絞らない。
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function whereContains(Builder $query, string $column, string $needle): void
    {
        if ($needle !== '') {
            $query->where($query->qualifyColumn($column), 'like', self::pattern($needle));
        }
    }

    /**
     * 住所（都道府県名＋住所・画面に出す字）に字が含まれる物に絞る。都道府県と住所をまたぐ字（「長野県木曽」）も当たる。
     * 都道府県の名前は SQL の ELT で、番号から Prefecture の表の名前を引いて組む（名前を DB に二重に持たない）。
     * 都道府県も住所も無い行は当たらない。字が空なら絞らない。
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function whereAddressContains(Builder $query, string $needle): void
    {
        if ($needle === '') {
            return;
        }

        $names = array_map(Prefecture::name(...), Prefecture::codes());

        // 列の名前は一覧の表（sites・kitchens）の列。どちらの一覧も表を 1 つだけ引くので、表の名前を付けない
        $query->whereRaw(
            'CONCAT(COALESCE(ELT(prefecture'.str_repeat(', ?', count($names))."), ''), COALESCE(address, '')) LIKE ?",
            [...$names, self::pattern($needle)],
        );
    }

    /**
     * 1 ページ 20 件で送る。先に数え、page は 1 から最後のページの間に寄せる（数でない値は 1・大きすぎる値は最後のページ）。
     * ページのリンクには、空でない絞り込みの条件だけを付ける（受けた値のうち、使った物だけを引き継ぐ）。
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  並びを決めた物
     * @param  array<string, string>  $filters  絞り込みの条件（名前 => 値・空は条件なし）
     * @return LengthAwarePaginator<int, TModel>
     */
    public static function paginate(Builder $query, mixed $page, array $filters): LengthAwarePaginator
    {
        $total = $query->count();
        $last = max(1, (int) ceil($total / self::PER_PAGE));
        $page = filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $query
            ->paginate(self::PER_PAGE, ['*'], 'page', is_int($page) ? min($page, $last) : 1, $total)
            ->appends(array_filter($filters, fn (string $value): bool => $value !== ''));
    }

    /** 部分一致の LIKE の形。% と _ と \ は字のまま比べる（MySQL の既定の escape の字 \ で外す） */
    private static function pattern(string $needle): string
    {
        return '%'.addcslashes($needle, '\\%_').'%';
    }
}
