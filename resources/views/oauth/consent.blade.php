@extends('mcp::oauth.layout')

@section('content')
    <h1>{{ trans('mcp::strings.oauth.heading', ['app' => $client->name]) }}</h1>
    <p class="muted">{{ trans('mcp::strings.oauth.unverified') }}</p>
    <p>{{ trans('mcp::strings.oauth.redirect') }} <code>{{ $redirectHost }}</code></p>
    @if ($loopback)
        <p class="warn">{{ trans('mcp::strings.oauth.loopback') }}</p>
    @endif
    <p class="muted">{{ trans('mcp::strings.oauth.signed_in_as', ['user' => $user->username]) }}</p>

    <form method="POST" action="{{ route('mcp.oauth.consent') }}">
        @csrf
        <input type="hidden" name="request" value="{{ $requestId }}">

        @if ($servers->isEmpty())
            <p>{{ trans('mcp::strings.oauth.no_servers') }}</p>
        @elseif (!$server)
            <p>{{ trans('mcp::strings.oauth.pick_server') }}</p>
            <ul>
                @foreach ($servers as $option)
                    <li><a href="{{ route('mcp.oauth.consent', ['request' => $requestId, 'server' => $option->uuid]) }}">{{ $option->name }}</a></li>
                @endforeach
            </ul>
        @else
            <input type="hidden" name="server" value="{{ $server->uuid }}">
            <p>{{ trans('mcp::strings.oauth.server') }} <strong>{{ $server->name }}</strong>
                @if ($servers->count() > 1)
                    <a class="muted" href="{{ route('mcp.oauth.consent', ['request' => $requestId]) }}">{{ trans('mcp::strings.oauth.change') }}</a>
                @endif
            </p>
            <p>{{ trans('mcp::strings.oauth.permissions') }}</p>
            <ul>
                @foreach ($scopes as $scope => $label)
                    <li>
                        <label>
                            <input type="checkbox" name="scopes[]" value="{{ $scope }}" @checked(in_array($scope, $selected, true))>
                            <span>{{ $label }}@if (in_array($scope, $destructive, true)) <span class="warn">{{ trans('mcp::strings.oauth.destructive') }}</span>@endif @isset($descriptions[$scope])<br><span class="muted">{{ $descriptions[$scope] }}</span>@endisset</span>
                        </label>
                    </li>
                @endforeach
            </ul>
            <p class="muted">{{ trans('mcp::strings.oauth.revoke_hint') }}</p>
        @endif

        <div class="actions">
            <button type="submit" name="decision" value="deny">{{ trans('mcp::strings.oauth.deny') }}</button>
            @if ($server)
                <button type="submit" name="decision" value="allow" class="primary">{{ trans('mcp::strings.oauth.allow') }}</button>
            @endif
        </div>
    </form>
@endsection
