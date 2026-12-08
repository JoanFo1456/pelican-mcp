@extends('mcp::oauth.layout')

@section('content')
    <h1>{{ trans('mcp::strings.oauth.error_title') }}</h1>
    <p>{{ $message }}</p>
    <p class="muted">{{ trans('mcp::strings.oauth.error_hint') }}</p>
@endsection
