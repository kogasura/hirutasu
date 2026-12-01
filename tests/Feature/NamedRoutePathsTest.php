<?php

declare(strict_types=1);

use App\Mail\Ops\InviteMail;
use App\Models\Operator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

// パスを route 名から組んだ所で、外に出る URL の字が前と同じであることを確かめる（URL の設計の E）。
// ほかのテストが字で押さえていない所だけを見る。

it('店の登録の画面の「戻る」は /kitchen/login を指す', function (): void {
    $this->get('/kitchen/signup')
        ->assertOk()
        ->assertSee('<a class="back" href="'.url('/kitchen/login').'">', false);
});

it('使えない登録のリンクの画面の「登録をやり直す」は /kitchen/signup を指す', function (): void {
    $this->post('/kitchen/welcome/password', [
        'token' => 'nope',
        'password' => 'abcdefghijkl',
        'password_confirmation' => 'abcdefghijkl',
    ])
        ->assertOk()
        ->assertSee('このリンクは使えません')
        ->assertSee('href="'.url('/kitchen/signup').'"', false)
        ->assertSee('登録をやり直す');
});

it('運営者の招待のリンクは /ops/welcome?token=…&email=…（@ は %40）の形のまま', function (): void {
    Mail::fake();
    $me = Operator::factory()->create(['email' => 'me@hirutasu.example.jp']);

    $this->actingAs($me, 'operator')
        ->post('/ops/operators', ['email' => 'new-ops@hirutasu.example.jp', 'display_name' => '運営 次郎'])
        ->assertRedirect('/ops/operators');

    Mail::assertQueued(InviteMail::class, fn (InviteMail $mail): bool => $mail->hasTo('new-ops@hirutasu.example.jp')
        && preg_match(
            '#\A'.preg_quote(url('/ops/welcome'), '#').'\?token=[0-9a-f]+&email=new-ops%40hirutasu\.example\.jp\z#',
            $mail->inviteUrl,
        ) === 1);
    Mail::assertQueuedCount(1);
});
