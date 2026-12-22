<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\OperatorInviteRequest;
use App\Http\Requests\Ops\OperatorRenameRequest;
use App\Models\Operator;
use App\Services\Ops\InvitationRefused;
use App\Services\Ops\OperatorAdmin;
use App\Services\Ops\OperatorInvitation;
use DomainException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 運営者の一覧・招待・名前の変更・招待の送り直し・停止／再開（設計書 §13-2・§11-5）。画面はユーザー管理の「運営者」。
 * 招待と送り直しは OperatorInvitation、名前の変更・停止・再開は OperatorAdmin が書く。どれも書いた後に一覧へ戻す（PRG）。
 * 断ったときの文は Service の文をそのまま出す（メールは文に入らない）。
 */
final class OperatorController extends Controller
{
    public function __construct(
        private readonly OperatorAdmin $admin,
        private readonly OperatorInvitation $invitation,
    ) {}

    /** 一覧は id の順に 20 件ずつ（?page=） */
    public function index(Request $request): View
    {
        return view('ops.operators.index', [
            'operators' => $this->admin->paginate($request->query('page')),
        ]);
    }

    public function store(#[CurrentUser('operator')] Operator $me, OperatorInviteRequest $request): RedirectResponse
    {
        try {
            $this->invitation->invite($request->email(), $me, $request->displayName());
        } catch (InvitationRefused $e) {
            return redirect()->route('ops.operators.index')
                ->withErrors(['email' => $e->getMessage()])
                ->withInput($request->only(['email', 'display_name']));
        }

        return self::backToIndex('operator-invite', '招待を送りました');
    }

    public function edit(Operator $operator): View
    {
        return view('ops.operators.edit', ['operator' => $operator]);
    }

    public function update(#[CurrentUser('operator')] Operator $me, OperatorRenameRequest $request, Operator $operator): RedirectResponse
    {
        $this->admin->rename($operator, $request->displayName(), $me);

        return self::backToIndex('operator-'.$operator->id, '名前を変更しました');
    }

    public function resendInvite(#[CurrentUser('operator')] Operator $me, Operator $operator): RedirectResponse
    {
        try {
            $this->invitation->resend($operator, $me);
        } catch (InvitationRefused $e) {
            // 送り直しのボタンは招待中の行にだけある。止めた人・パスワードを決めた人への断りは、その行の操作の下に出す
            $operator->refresh();
            $for = $operator->disabled_at === null && $operator->password_set_at === null
                ? 'operator-resend-'.$operator->id
                : 'operator-'.$operator->id;

            return self::backToIndex($for, $e->getMessage(), 'alert');
        }

        return self::backToIndex('operator-resend-'.$operator->id, '招待を送り直しました');
    }

    public function disable(#[CurrentUser('operator')] Operator $me, Operator $operator): RedirectResponse
    {
        try {
            $this->admin->disable($operator, $me);
        } catch (DomainException $e) {
            return self::backToIndex('operator-'.$operator->id, $e->getMessage(), 'alert');
        }

        return self::backToIndex('operator-'.$operator->id, '停止しました', 'quiet');
    }

    public function enable(#[CurrentUser('operator')] Operator $me, Operator $operator): RedirectResponse
    {
        $this->admin->enable($operator, $me);

        return self::backToIndex('operator-'.$operator->id, '再開しました');
    }

    /** 一覧へ戻し、for と同じ名前の form の下に知らせを出す */
    private static function backToIndex(string $for, string $text, string $tone = 'ok'): RedirectResponse
    {
        return redirect()->route('ops.operators.index')->with('notice', [
            'for' => $for,
            'text' => $text,
            'tone' => $tone,
        ]);
    }
}
