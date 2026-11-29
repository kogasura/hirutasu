<?php

declare(strict_types=1);

use App\Mail\Ops\InviteMail;
use App\Mail\Ops\KitchenStartedNoticeMail;
use App\Mail\Ops\PasswordResetMail;

// 運営者へのメール（招待・再設定・店の登録の知らせ）。設計書 §11-5・§12-2・§6-1 O-8。
// キュー・暗号・差出人と text の決まりは KitchenMailsTest で 6 つのメールまとめて確かめる。

it('招待と再設定は、件名が短い日本語で、本文は決まった文になる', function (): void {
    $invite = new InviteMail(OPS_INVITE_URL);
    $invite->assertHasSubject('【昼タス】運営者の招待');
    $invite->assertSeeInText('期限は 72 時間です。');

    $reset = new PasswordResetMail(OPS_RESET_URL);
    $reset->assertHasSubject('【昼タス】運営者のパスワードの再設定');
    $reset->assertSeeInText('パスワードを決め直してください。');
});

it('店の登録の知らせは、店の名前・日時・id を載せる', function (): void {
    $mail = new KitchenStartedNoticeMail('ひるたす弁当 & 惣菜', '2026-11-29 12:34', 42);

    $mail->assertHasSubject('【昼タス】店の登録の知らせ');
    $mail->assertSeeInText('店の名前: ひるたす弁当 & 惣菜');
    $mail->assertSeeInText('日時: 2026-11-29 12:34');
    $mail->assertSeeInText('店の id: 42');
});

it('店の登録の知らせは、オーナーの PII を受け取る口を持たない', function (): void {
    $ref = new ReflectionClass(KitchenStartedNoticeMail::class);
    $constructor = $ref->getConstructor();
    assert($constructor !== null);

    $params = array_map(fn (ReflectionParameter $p): string => $p->getName(), $constructor->getParameters());
    expect($params)->toBe(['kitchenName', 'startedAtJst', 'kitchenId']);

    // 本文に渡る値（public な持ち物）も、この 3 つだけ
    $own = array_values(array_filter(
        $ref->getProperties(ReflectionProperty::IS_PUBLIC),
        fn (ReflectionProperty $p): bool => $p->getDeclaringClass()->getName() === KitchenStartedNoticeMail::class,
    ));
    expect(array_map(fn (ReflectionProperty $p): string => $p->getName(), $own))
        ->toBe(['kitchenName', 'startedAtJst', 'kitchenId']);
});

it('店の登録の知らせの件名と本文に、メール・電話・氏名の字が無い', function (): void {
    $mail = new KitchenStartedNoticeMail('ひるたす弁当', '2026-11-29 12:34', 42);
    $mail->to(OPS_MAIL_TO);

    $text = $mail->render();
    $subject = (string) $mail->envelope()->subject;

    foreach ([$text, $subject] as $shown) {
        expect($shown)->not->toContain('@')
            ->and($shown)->not->toMatch('/0\d{1,4}-?\d{1,4}-?\d{3,4}/')
            ->and($shown)->not->toContain('氏名')
            ->and($shown)->not->toContain('電話')
            ->and($shown)->not->toContain('メール');
    }
});
