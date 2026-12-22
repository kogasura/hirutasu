{{--
  確かめてから送る操作（運営者のユーザー管理の停止・再開、現場の詳細の QR の出し直す、現場を停止・現場を再開、店の詳細の店とログインの停止・再開）。行のボタン（variant=outline・.ops-actions--boxed の中で枠のある小さいボタンになる）を押すと、確かめのダイアログ（<dialog>・showModal）を開く。
  ダイアログ: 見出し（title）・対象（target・メールなど 1 行）・文（message）・主のボタン（label と同じ字）と「やめる」。
  主のボタンで form を送る。Esc と「やめる」で閉じ、フォーカスは行のボタンへ戻す。開いたときのフォーカスは「やめる」。
  動きは public/js/app.js の confirmDialog。JS が読めない・showModal の無いブラウザでは、行のボタンが 1 回で送る。
  form・CSRF・送っている間の止め（主のボタンが「送っています」）・知らせは <x-action-form> と同じ。
  name: 1 つの画面の中で重ならない名前（見出しの id に使う）。
  danger: 取り返しに気を付けてほしい操作（現場・店・ログインの停止）で渡すと、ダイアログの主のボタンを赤にする（.btn--danger・ops.css・D-100）。行のボタンは変えない。
--}}
@props(['action', 'name', 'label', 'title', 'target', 'message', 'notice' => null, 'danger' => false])
<x-action-form :action="$action" :notice="$notice" {{ $attributes }}>
    <div class="ops-confirm" x-data="confirmDialog" data-label="{{ $label }}">
        <x-button type="submit" variant="outline" x-ref="opener" x-on:click="open">{{ $label }}</x-button>
        <dialog class="ops-dialog" x-ref="dialog" x-on:close="restoreFocus" aria-labelledby="{{ $name }}-title">
            <h2 class="ops-dialog__title" id="{{ $name }}-title">{{ $title }}</h2>
            <p class="ops-dialog__target">{{ $target }}</p>
            <p class="ops-dialog__text">{{ $message }}</p>
            <div class="ops-actions">
                <x-button type="submit" :class="$danger ? 'btn--danger' : null" x-bind:aria-busy="busy" x-bind:class="busyClass"><span class="btn__label"><span x-text="confirmText">{{ $label }}</span><span class="btn__sizer" aria-hidden="true">送っています</span></span></x-button>
                <x-button variant="text" x-ref="cancel" x-on:click="cancel">やめる</x-button>
            </div>
        </dialog>
    </div>
</x-action-form>
