<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Text\JpText;
use App\Models\Operator;
use App\Services\Ops\InvitationRefused;
use App\Services\Ops\OperatorInvitation;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * 最初の運営者を招待する（設計書 §11-5 の 1）。2 人目からは画面で招待する。
 * 有効な運営者（パスワードを決めていて、止めていない）が 1 人でもいれば断る。
 * 同じメールで招待しただけの運営者（パスワードをまだ決めていない・止めていない）がいれば、行を作らずに送り直す。
 * リンクと token は出力に出さない（メールでだけ届ける）。
 */
final class CreateOperator extends Command
{
    protected $signature = 'hirutasu:create-operator
        {email : 招待する人のメール}
        {--name= : 運営者の表示名（1〜50 字）}';

    protected $description = '最初の運営者を招待する';

    public function handle(OperatorInvitation $invitation): int
    {
        $hasActive = Operator::query()
            ->whereNotNull('password_set_at')
            ->whereNull('disabled_at')
            ->exists();

        if ($hasActive) {
            $this->error('有効な運営者がもういます。2 人目からは画面で招待してください。');

            return self::FAILURE;
        }

        $email = $this->argument('email');
        $name = $this->option('name');

        if (! is_string($name)) {
            $this->error('--name で表示名を渡してください。');

            return self::FAILURE;
        }

        // 照合順序が大小を区別しないので、前後の空白だけ落として引く（Operator::emailTaken と同じ）
        $pending = Operator::query()
            ->where('email', JpText::trim($email))
            ->whereNull('password_set_at')
            ->whereNull('disabled_at')
            ->first();

        try {
            if ($pending === null) {
                $invitation->invite($email, $name, null);
            } else {
                $invitation->resend($pending, null);
            }
        } catch (InvitationRefused|InvalidArgumentException $e) {
            // 例外の文にメールは入らない
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('招待のメールを積みました。');

        return self::SUCCESS;
    }
}
