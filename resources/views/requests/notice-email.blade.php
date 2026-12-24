<!doctype html><html lang="en"><head><meta charset="utf-8"><title>{{ $heading }}</title></head><body>
<h1>{{ $heading }}</h1>
<p>{{ $summary }}</p>
@if ($quote !== null)
<blockquote>{!! nl2br(e($quote)) !!}</blockquote>
@endif
<p><a href="{{ $requestUrl }}">Open the request</a></p>
<p>Answer on the request's page. A reply to this email does not reach it.</p>
</body></html>
