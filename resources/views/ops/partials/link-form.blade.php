{{--
    メールのリンクの画面（ops.welcome・ops.reset）の 2 つの形。token と email は hidden で送る。
    - form（App\Http\Controllers\Ops\LinkPage::STATE_FORM）: 確かめた後。パスワードを入れる欄。
    - それ以外（button）: リンクを開いただけ。ボタン（POST）で確かめる（開いただけでは token を使わない）。
    渡す物: $state・$token・$email・$checkAction・$storeAction・$checkLabel・$passwordLabel
--}}
@if ($state === \App\Http\Controllers\Ops\LinkPage::STATE_FORM)
    <x-action-form :action="$storeAction" submit="パスワードを確定する" class="content">
        <input type="hidden" name="token" value="{{ $token }}">
        <input type="hidden" name="email" value="{{ $email }}">
        <x-field name="password" :label="$passwordLabel" type="password" autocomplete="new-password" minlength="12" maxlength="72" />
    </x-action-form>
@else
    <x-action-form :action="$checkAction" :submit="$checkLabel" class="content">
        <input type="hidden" name="token" value="{{ $token }}">
        <input type="hidden" name="email" value="{{ $email }}">
    </x-action-form>
@endif
