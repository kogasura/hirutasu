<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Services\Ops\KitchenAccountDirectory;
use App\Services\Ops\ListSearch;
use App\Services\Ops\OwnerLoginControl;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 店のアカウント（オーナーのログイン）の一覧と、停止／再開（店の「アカウントと招待」・設計書 §6-1 O-7）。
 * 停止・再開は OwnerLoginControl（店の詳細の「オーナーのログインを止める／戻す」と同じ物）を呼び、POST の後に一覧へ戻す（PRG）。
 * 戻り先は一覧だけ。一覧の条件（絞り込みと page）は POST の URL の query で受け、index と同じ決まりで読み直してから付ける
 * （知らない値は捨てる。戻り先の URL を入力から受けない）。
 */
final class KitchenAccountController extends Controller
{
    public function __construct(
        private readonly KitchenAccountDirectory $directory,
        private readonly OwnerLoginControl $control,
    ) {}

    /**
     * 一覧。GET の条件（?email=&name=&status=）で絞る。決まりは KitchenAccountDirectory::paginate と ListSearch。
     */
    public function index(Request $request): View
    {
        $filters = self::filters($request);
        $accounts = $this->directory->paginate($filters, $request->query('page'));
        $listQuery = array_filter($filters, fn (string $value): bool => $value !== '');

        if ($accounts->currentPage() > 1) {
            $listQuery['page'] = $accounts->currentPage();
        }

        return view('ops.kitchen-accounts.index', [
            'accounts' => $accounts,
            'strayNotice' => self::strayNotice($request, array_map(fn (KitchenAccount $account): int => $account->id, $accounts->items())),
            'hasAccounts' => $accounts->total() > 0 || $this->directory->hasAny(),
            'invitations' => $this->directory->pendingInvitations(),
            'filters' => $filters,
            'filtered' => implode('', $filters) !== '',
            'listQuery' => $listQuery,
        ]);
    }

    public function disable(#[CurrentUser('operator')] Operator $operator, Request $request, KitchenAccount $kitchenAccount): RedirectResponse
    {
        $changed = $this->control->disable(self::kitchenOf($kitchenAccount), $operator);

        return self::backToIndex($request, $kitchenAccount, $changed ? '停止しました' : 'もう停止してあります', 'quiet');
    }

    public function enable(#[CurrentUser('operator')] Operator $operator, Request $request, KitchenAccount $kitchenAccount): RedirectResponse
    {
        $changed = $this->control->enable(self::kitchenOf($kitchenAccount), $operator);

        return self::backToIndex($request, $kitchenAccount, $changed ? '再開しました' : 'もう再開してあります');
    }

    /**
     * 停止・再開の知らせのうち、その行が今のページに無い物（条件から外れた・ページが寄った）の名前。表の上に出す。
     *
     * @param  array<int, int>  $shownIds
     */
    private static function strayNotice(Request $request, array $shownIds): ?string
    {
        $notice = $request->session()->get('notice');
        $for = is_array($notice) ? ($notice['for'] ?? null) : null;

        if (! is_string($for) || preg_match('/^kitchen-account-(\d+)$/', $for, $m) !== 1) {
            return null;
        }

        return in_array((int) $m[1], $shownIds, true) ? null : $for;
    }

    /**
     * 絞り込みの条件。知らない値（配列・選べない状態・長すぎる字）は無いのと同じに扱う。
     *
     * @return array{email: string, name: string, status: string}
     */
    private static function filters(Request $request): array
    {
        return [
            'email' => ListSearch::text($request->query('email')),
            'name' => ListSearch::text($request->query('name')),
            'status' => ListSearch::choice($request->query('status'), KitchenAccountDirectory::STATUSES),
        ];
    }

    /** アカウントの店。消した店のアカウントは一覧に出さないので 404（店の詳細の口と同じ） */
    private static function kitchenOf(KitchenAccount $account): Kitchen
    {
        $kitchen = $account->kitchen;

        if ($kitchen === null) {
            abort(404);
        }

        return $kitchen;
    }

    /** 一覧へ戻す。絞り込みの条件と page（2 以上の数）だけを付け、その行の form の下に知らせを出す */
    private static function backToIndex(Request $request, KitchenAccount $account, string $text, string $tone = 'ok'): RedirectResponse
    {
        $query = array_filter(self::filters($request), fn (string $value): bool => $value !== '');
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);

        if (is_int($page)) {
            $query['page'] = $page;
        }

        return redirect()->route('ops.kitchen_accounts.index', $query)->with('notice', [
            'for' => 'kitchen-account-'.$account->id,
            'text' => $text,
            'tone' => $tone,
        ]);
    }
}
