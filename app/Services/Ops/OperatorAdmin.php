<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Models\Operator;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\TrustedDevices;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use LogicException;

/**
 * 運営者の一覧と、名前の変更・止める・戻す（設計書 §11-5 の 5・§4-2・Q-10）。招待と送り直しは OperatorInvitation。
 * 止めた運営者は、次の要求でログインしていない扱いになる（ActiveEloquentUserProvider が止めた行を返さない）。
 * 招待中の人を止めると、招待のリンク（operator_invites の token）も消す。戻した後は送り直す。
 * 止めると、その人の信じた端末も消す（D-105）。戻しても端末は戻らない（次のログインでコードを聞く）。
 * 止めるときにログインの版（login_version）も上げる。戻した後も、止める前のセッションでは入れない（App\Auth\OperatorLoginVersion）。
 * 監査の metadata に名前とメールを書かない。
 */
final class OperatorAdmin
{
    /** 招待の broker の名前（config/auth.php） */
    private const string INVITE_BROKER = 'operator_invites';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TrustedDevices $devices,
    ) {}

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

    /** 状態の字（一覧と詳細で同じ字を出す） */
    public static function stateLabel(Operator $operator): string
    {
        return match (self::state($operator)) {
            'disabled' => '停止中',
            'invited' => '招待中',
            'active' => '利用中',
        };
    }

    /**
     * ユーザー名を変える。変わらなければ何もしない（監査も書かない）。
     */
    public function rename(Operator $operator, string $displayName, Operator $by): void
    {
        DB::transaction(function () use ($operator, $displayName, $by): void {
            $target = Operator::query()->lockForUpdate()->findOrFail($operator->id);

            if ($target->display_name === $displayName) {
                return;
            }

            $target->forceFill(['display_name' => $displayName]);
            $target->save();

            $this->audit->write(ActorType::Operator, $by->id, 'operator.renamed', 'operator', $target->id);
        });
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
            $this->devices->forgetAll($target);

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

    /** disabled_at を書き（止めるときはログインの版も上げ）、監査を 1 行書く。tx の中で呼ぶ */
    private function setDisabled(Operator $target, Operator $by, bool $disable): void
    {
        StateWrites::run(function () use ($target, $disable): void {
            $target->forceFill([
                'disabled_at' => $disable ? CarbonImmutable::now('UTC') : null,
                'login_version' => $target->login_version + ($disable ? 1 : 0),
            ]);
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
