<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\OperatorInviteRequest;
use App\Models\Operator;
use App\Services\Ops\InvitationRefused;
use App\Services\Ops\OperatorAdmin;
use App\Services\Ops\OperatorInvitation;
use DomainException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * 運営者の一覧・招待・招待の送り直し・止める／戻す（設計書 §13-2・§11-5）。
 * 招待と送り直しは OperatorInvitation、止める・戻すは OperatorAdmin が書く。どれも POST の後に一覧へ戻す（PRG）。
 * 断ったときの文は Service の文をそのまま出す（メールは文に入らない）。
 */
final class OperatorController extends Controller
{
    public function __construct(
        private readonly OperatorAdmin $admin,
        private readonly OperatorInvitation $invitation,
    ) {}

    public function index(#[CurrentUser('operator')] Operator $me): View
    {
        return view('ops.operators.index', [
            'rows' => $this->admin->list(),
            'me' => $me,
        ]);
    }

    public function store(#[CurrentUser('operator')] Operator $me, OperatorInviteRequest $request): RedirectResponse
    {
        try {
            $this->invitation->invite($request->email(), $request->displayName(), $me);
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

    public function resendInvite(#[CurrentUser('operator')] Operator $me, Operator $operator): RedirectResponse
    {
        try {
            $this->invitation->resend($operator, $me);
        } catch (InvitationRefused $e) {
            return self::backToIndex($operator, $e->getMessage(), 'alert');
        }

        return self::backToIndex($operator, '招待を送り直しました');
    }

    public function disable(#[CurrentUser('operator')] Operator $me, Operator $operator): RedirectResponse
    {
        try {
            $this->admin->disable($operator, $me);
        } catch (DomainException $e) {
            return self::backToIndex($operator, $e->getMessage(), 'alert');
        }

        return self::backToIndex($operator, '止めました', 'quiet');
    }

    public function enable(#[CurrentUser('operator')] Operator $me, Operator $operator): RedirectResponse
    {
        $this->admin->enable($operator, $me);

        return self::backToIndex($operator, '戻しました');
    }

    /** 一覧へ戻し、その運営者の行の下に知らせを出す */
    private static function backToIndex(Operator $operator, string $text, string $tone = 'ok'): RedirectResponse
    {
        return redirect()->route('ops.operators.index')->with('notice', [
            'for' => 'operator-'.$operator->id,
            'text' => $text,
            'tone' => $tone,
        ]);
    }
}
