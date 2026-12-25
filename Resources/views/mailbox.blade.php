@extends('layouts.app')

@section('title_full', 'Discord - '.$mailbox->name)

@section('sidebar')
    @include('partials/sidebar_menu_toggle')
    @include('mailboxes/sidebar_menu')
@endsection

@section('content')
    @php
        $selected = old('channel_id', $channel ? $channel->channel_id : '');
        $listed = collect($servers)->contains(function ($channels) use ($selected) {
            return isset($channels[$selected]);
        });
    @endphp

    <div class="section-heading">
        Discord
    </div>

    @include('partials/flash_messages')

    <div class="row-container form-container">
        @if (!$has_bot)
            <div class="alert alert-info">
                <a href="{{ route('settings', ['section' => 'discordintegration']) }}">{{ __('Set up the Discord bot') }}</a> {{ __('before choosing a channel.') }}
            </div>
        @else
            @if ($error)
                <div class="alert alert-danger">{{ $error }}</div>
            @endif

            @if ($channel && $channel->last_error)
                <div class="alert alert-warning">
                    {{ __('Some messages could not be sent to Discord on :date.', ['date' => App\User::dateFormat($channel->last_error_at)]) }}
                    {{ $channel->last_error }}
                    {{ __('Fix the problem, then click Save to try again.') }}
                </div>
            @endif

            <form class="form-horizontal margin-top" method="POST" action="">
                {{ csrf_field() }}

                <div class="form-group{{ $errors->has('channel_id') ? ' has-error' : '' }}">
                    <label for="channel_id" class="col-sm-2 control-label">{{ __('Channel') }}</label>
                    <div class="col-sm-6">
                        <select id="channel_id" name="channel_id" class="form-control input-sized">
                            <option value="">{{ __('None') }}</option>
                            @if ($channel && !$listed && $selected == $channel->channel_id)
                                <option value="{{ $channel->channel_id }}" selected>#{{ $channel->channel_name }}</option>
                            @endif
                            @foreach ($servers as $server => $channels)
                                <optgroup label="{{ $server }}">
                                    @foreach ($channels as $id => $name)
                                        <option value="{{ $id }}" @if ((string) $id === (string) $selected) selected @endif>#{{ $name }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        @include('partials/field_error', ['field' => 'channel_id'])
                        <p class="form-help">{{ __('Each ticket in this mailbox will get its own private thread in this channel. Two mailboxes cannot share a channel.') }}</p>
                    </div>
                </div>

                <div class="form-group">
                    <label for="enabled" class="col-sm-2 control-label">{{ __('Active') }}</label>
                    <div class="col-sm-6">
                        <div class="controls">
                            <div class="onoffswitch-wrap">
                                <div class="onoffswitch">
                                    <input type="checkbox" name="enabled" value="1" id="enabled" class="onoffswitch-checkbox" @if (!$channel || $channel->enabled) checked="checked" @endif>
                                    <label class="onoffswitch-label" for="enabled"></label>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <div class="col-sm-6 col-sm-offset-2">
                        <button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
                    </div>
                </div>
            </form>
        @endif
    </div>
@endsection
