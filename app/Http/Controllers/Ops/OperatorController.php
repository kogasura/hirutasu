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
 * 運営者の一覧・招待・詳細・名前の変更・招待の送り直し・停止／再開（設計書 §13-2・§11-5）。画面はユーザー管理。
 * 招待と送り直しは OperatorInvitation、名前の変更・停止・再開は OperatorAdmin が書く。
 * 書いた後は、招待は一覧へ、ほかは詳細へ戻す（PRG）。
 * 断ったときの文は Service の文をそのまま出す（メールは文に入らない）。
 */
final class OperatorController extends Controller
{
    /** 詳細での操作の後の知らせを出す所の名前（ops/operators/show のいちばん上） */
    public const string NOTICE = 'operator';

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

        return redirect()->route('ops.operators.index')->with('notice', [
            'for' => 'operator-invite',
            'text' => '招待を送りました',
            'tone' => 'ok',
        ]);
    }

    public function show(#[CurrentUser('operator')] Operator $me, Operator $operator): View
    {
        return view('ops.operators.show', [
            'operator' => $operator,
            'isMe' => $operator->is($me),
        ]);
    }

    public function update(#[CurrentUser('operator')] Operator $me, OperatorRenameRequest $request, Operator $operator): RedirectResponse
    {
        $this->admin->rename($operator, $request->displayName(), $me);

        return self::backToDetail($operator, '名前を変更しました');
    }

    public function resendInvite(#[CurrentUser('operator')] Operator $me, Operator $operator): RedirectResponse
    {
        try {
            $this->invitation->resend($operator, $me);
        } catch (InvitationRefused $e) {
            return self::backToDetail($operator, $e->getMessage(), 'alert');
        }

        return self::backToDetail($operator, '招待を送り直しました');
    }

    public function disable(#[CurrentUser('operator')] Operator $me, Operator $operator): RedirectResponse
    {
        try {
            $this->admin->disable($operator, $me);
        } catch (DomainException $e) {
            return self::backToDetail($operator, $e->getMessage(), 'alert');
        }

        return self::backToDetail($operator, '停止しました', 'quiet');
    }

    public function enable(#[CurrentUser('operator')] Operator $me, Operator $operator): RedirectResponse
    {
        $this->admin->enable($operator, $me);

        return self::backToDetail($operator, '再開しました');
    }

    /** 詳細へ戻し、知らせを出す */
    private static function backToDetail(Operator $operator, string $text, string $tone = 'ok'): RedirectResponse
    {
        return redirect()->route('ops.operators.show', $operator)->with('notice', [
            'for' => self::NOTICE,
            'text' => $text,
            'tone' => $tone,
        ]);
    }
}
