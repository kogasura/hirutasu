{{--
    運営者（ops）の画面の骨。見本は無いので、弁当屋の見本の appbar の形に合わせる。骨は layouts.guest を使う。
    @section('title')・@section('heading') の見出し・右の添え字は「運営」で決まり・@section('content') の中身。
    戻るのある画面は @section('back_url') と @section('back_label') を足す（戻るの下に見出し）。
--}}
@extends('layouts.guest')

@section('shopname', '運営')
