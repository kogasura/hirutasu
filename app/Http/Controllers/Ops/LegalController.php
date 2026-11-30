<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Domain\Seller\AddressMode;
use App\Domain\Time\JstDate;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\SellerVersionRequest;
use App\Models\Operator;
use App\Models\Seller;
use App\Services\Ops\SellerVersions;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * 表記（売り手の版の一覧・版を足す・設計書 §13-2・§6-1 O-12）。
 * 書くのは SellerVersions。足した後は一覧へ戻す（PRG）。
 */
final class LegalController extends Controller
{
    public function __construct(private readonly SellerVersions $versions) {}

    /** 版の一覧（新しい順）と、今の版の中身 */
    public function index(): View
    {
        return view('ops.legal.index', [
            'versions' => Seller::query()->orderByDesc('valid_from')->orderByDesc('id')->get(),
            'current' => Seller::current(CarbonImmutable::now('UTC')),
            'addressModes' => self::addressModes(),
        ]);
    }

    /** 今の版の値を入れた form。使い始める日の既定は今日（JST） */
    public function create(): View
    {
        return view('ops.legal.create', [
            'current' => Seller::current(CarbonImmutable::now('UTC')),
            'today' => JstDate::dateOf(CarbonImmutable::now('UTC')),
            'addressModes' => self::addressModes(),
        ]);
    }

    public function store(#[CurrentUser('operator')] Operator $operator, SellerVersionRequest $request): RedirectResponse
    {
        $added = $this->versions->add($request->sellerData(), $request->validFrom(), $operator);

        return redirect()->route('ops.legal.index')->with('notice', [
            'for' => 'legal',
            'text' => $added !== null ? '版を足しました' : '前の版と同じなので、足していません',
            'tone' => $added !== null ? 'ok' : 'quiet',
        ]);
    }

    /**
     * 住所と電話の出し方の選択肢（値 => 字）。
     *
     * @return array<string, string>
     */
    private static function addressModes(): array
    {
        return [
            AddressMode::Shown->value => '表記に出す',
            AddressMode::OnRequest->value => '請求があったら開示する',
        ];
    }
}
