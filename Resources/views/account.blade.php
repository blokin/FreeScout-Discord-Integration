@extends('layouts.app')

@section('title_full', 'Discord - '.$user->getFullName())

@section('sidebar')
    @include('partials/sidebar_menu_toggle')
    @include('users/sidebar_menu', ['users' => []])
@endsection

@section('content')
    <div class="section-heading">
        Discord
    </div>

    @include('partials/flash_messages')

    <div class="row-container form-container">
        @if ($account)
            <p>{{ __('Linked to the Discord account') }} <strong>{{ $account->discord_name }}</strong>.</p>
            <form method="POST" action="{{ route('discordintegration.account.disconnect') }}">
                {{ csrf_field() }}
                <button type="submit" class="btn btn-default">{{ __('Disconnect') }}</button>
            </form>
        @elseif ($has_login)
            <p>{{ __('Link your Discord account to answer tickets from Discord as yourself.') }}</p>
            <form method="POST" action="{{ route('discordintegration.account.connect') }}">
                {{ csrf_field() }}
                <button type="submit" class="btn btn-primary">{{ __('Connect Discord') }}</button>
            </form>
        @else
            <p>{{ __('Discord login has not been set up yet. Ask an administrator.') }}</p>
        @endif
    </div>
@endsection
