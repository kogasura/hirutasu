@extends('layouts.guest')

@php
    // 戻る先は、このサイトの中の前の画面だけ（外のサイトから来たときや、前の画面が分からないときは、はじめの画面）
    $previous = url()->previous('/');
    $origin = request()->getSchemeAndHttpHost();
    $back = str_starts_with($previous, $origin . '/') ? $previous : '/';
@endphp

@section('title', '時間が切れました')
@section('heading', '時間が切れました')

@section('content')
    <p class="lead">もう一度押してください。</p>
    <a class="btn btn--fill" href="{{ $back }}">前の画面に戻る</a>
@endsection
