{{--
    運営者のログインの前の画面（ログイン・パスワードの再設定・招待の受け取り）の骨。サイドメニューは出さない（admin-design L-8）。
    スマホの骨（layouts.guest）のまま。見た目は弁当屋の見本の appbar の形で、右の添え字は「運営」で決まり。
    @section('title')・@section('heading') の見出し・@section('content') の中身。
    戻るのある画面は @section('back_url') と @section('back_label') を足す（戻るの下に見出し）。
    ログインした後の画面の骨は layouts.ops（PC・サイドメニュー）。
--}}
@extends('layouts.guest')

@section('shopname', '運営')
