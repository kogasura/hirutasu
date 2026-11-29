<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title>{{ config('app.name') }}</title>

        {{-- Vite を使わない（設計書 §8・D-23）。画面の CSS は後で public/ に置く --}}
        <style>
            :root { color-scheme: light; }
            body { margin: 0; padding: 24px; color: #1a1a1a; background: #fff; font-family: sans-serif; }
        </style>
    </head>
    <body>
        <h1>昼タス</h1>
    </body>
</html>
