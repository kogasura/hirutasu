{{--
  404 の画面。店・運営者・注文者の全部の組で共通。
  下に表記とプライバシーへのリンクを置く（設計書 §13-2 の D-42 の 8）。店と運営者の 404 にも出る。
--}}
@extends('layouts.guest')

@section('title', 'ページが見つかりません')
@section('heading', 'ページが見つかりません')

@section('content')
    <p class="lead">アドレスを確かめてください。</p>
    <footer class="g-foot">
        <a href="{{ route('public.guest.legal') }}">特定商取引法に基づく表記</a>
        <a href="{{ route('public.guest.privacy') }}">プライバシー</a>
        <p>昼タス</p>
    </footer>
@endsection
