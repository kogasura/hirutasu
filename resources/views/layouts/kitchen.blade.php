{{--
    弁当屋（kitchen）の画面の骨。見本 g-*.html の appbar の形。骨は layouts.guest と同じなので、それを使う。
    @section('title')・@section('heading') の見出し・@section('shopname') の店の名前・@section('content') の中身。
    戻るのある画面は @section('back_url') と @section('back_label') を足す（戻るの下に見出し）。
--}}
@extends('layouts.guest')
