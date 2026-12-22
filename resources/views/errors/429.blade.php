@extends('layouts.guest')

@section('title', '回数が多すぎます')
@section('heading', '回数が多すぎます')

@section('content')
    <p class="lead">{{ $lead ?? '少し待ってから、もう一度開いてください。' }}</p>
@endsection
