<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use App\Models\Operator;
use App\Services\Audit\AuditLogger;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use LogicException;

/**
 * 運営者の一覧と、止める・戻す（設計書 §11-5 の 5・§4-2・Q-10）。招待と送り直しは OperatorInvitation。
 * 止めた運営者は、次の要求でログインしていない扱いになる（ActiveEloquentUserProvider が止めた行を返さない）。
 * 招待中の人を止めると、招待のリンク（operator_invites の token）も消す。戻した後は送り直す。
 * 監査の metadata にメールを書かない。
 */
final class OperatorAdmin
{
    /** 招待の broker の名前（config/auth.php） */
    private const string INVITE_BROKER = 'operator_invites';

    /** 監査で招待の日を引く action（最初の招待と送り直し） */
    private const array INVITE_ACTIONS = ['operator.invited', 'operator.invite_resent'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 運営者の一覧。id の順に 20 件ずつ（ListSearch::paginate・絞り込みは無い）。
     *
     * @return LengthAwarePaginator<int, Operator>
     */
    public function paginate(mixed $page): LengthAwarePaginator
    {
        return ListSearch::paginate(Operator::query()->orderBy('id'), $page, []);
    }

    /**
     * 運営者ごとの、最後に招待を送った時刻。招待の日は監査から引く（招待の token の行は、パスワードを決めると消える）。
     * 招待を送っていない人は入らない。運営者の数によらず、引くのは 1 本だけ。
     *
     * @param  iterable<Operator>  $operators
     * @return array<int, CarbonImmutable> 運営者の id → 時刻
     */
    public function lastInvitedAt(iterable $operators): array
    {
        $ids = [];
        foreach ($operators as $operator) {
            $ids[] = (string) $operator->id;
        }

        if ($ids === []) {
            return [];
        }

        $times = [];
        $logs = AuditLog::query()
            ->selectRaw('target_id, MAX(created_at) AS created_at')
            ->where('target_type', 'operator')
            ->whereIn('action', self::INVITE_ACTIONS)
            ->whereIn('target_id', $ids)
            ->groupBy('target_id')
            ->get();

        foreach ($logs as $log) {
            $times[(int) $log->target_id] = $log->created_at;
        }

        return $times;
    }

    /**
     * 運営者の状態。止めた／招待中（パスワードをまだ決めていない）／有効。
     *
     * @return 'active'|'invited'|'disabled'
     */
    public static function state(Operator $operator): string
    {
        return match (true) {
            $operator->disabled_at !== null => 'disabled',
            $operator->password_set_at === null => 'invited',
            default => 'active',
        };
    }

    /**
     * 運営者を止める。もう止めてあれば何もしない（押し直しで監査を重ねない）。
     * 招待中の人なら、招待のリンクも消す。
     *
     * @throws DomainException 自分を止めようとしたとき・有効な運営者が 1 人だけになるとき
     */
    public function disable(Operator $operator, Operator $by): void
    {
        DB::transaction(function () use ($operator, $by): void {
            // 数える行（パスワードを決めた、止めていない運営者）を id の順にロックしてから数える。
            // 2 人が同時に止め合っても、後の側は先の側が止めた後の数で決める
            $active = Operator::query()
                ->whereNotNull('password_set_at')
                ->whereNull('disabled_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            $target = Operator::query()->lockForUpdate()->findOrFail($operator->id);

            if ($target->disabled_at !== null) {
                return;
            }

            if ($target->id === $by->id) {
                throw new DomainException('自分は止められません');
            }

            // 招待だけの人は数えない（数えると、パスワードを決めた人がいなくなりうる・設計書 §11-5 の 5）
            if (in_array($target->id, $active, true) && count($active) <= 1) {
                throw new DomainException('有効な運営者が 1 人だけなので止められません');
            }

            $this->setDisabled($target, $by, true);

            // 止めている間に戻されても、前の招待のリンクを生き返らせない（同じ tx で消す）
            if ($target->password_set_at === null) {
                self::inviteBroker()->deleteToken($target);
            }
        });
    }

    /**
     * 止めた運営者を戻す。止めていなければ何もしない（押し直しで監査を重ねない）。
     */
    public function enable(Operator $operator, Operator $by): void
    {
        DB::transaction(function () use ($operator, $by): void {
            $target = Operator::query()->lockForUpdate()->findOrFail($operator->id);

            if ($target->disabled_at === null) {
                return;
            }

            $this->setDisabled($target, $by, false);
        });
    }

    /** disabled_at を書き、監査を 1 行書く。tx の中で呼ぶ */
    private function setDisabled(Operator $target, Operator $by, bool $disable): void
    {
        StateWrites::run(function () use ($target, $disable): void {
            $target->forceFill(['disabled_at' => $disable ? CarbonImmutable::now('UTC') : null]);
            $target->save();
        });

        $this->audit->write(
            ActorType::Operator,
            $by->id,
            $disable ? 'operator.disabled' : 'operator.enabled',
            'operator',
            $target->id,
        );
    }

    /** 招待の broker（operator_invites・72 時間） */
    private static function inviteBroker(): PasswordBroker
    {
        $broker = Password::broker(self::INVITE_BROKER);

        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('パスワードの broker の形が違います。');
        }

        return $broker;
    }
}
