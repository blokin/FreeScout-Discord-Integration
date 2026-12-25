@extends('layouts.app')

@section('title_full', 'Discord - '.$mailbox->name)

@section('sidebar')
    @include('partials/sidebar_menu_toggle')
    @include('mailboxes/sidebar_menu')
@endsection

@section('content')
    @php
        $selected = old('channel_id', $channel ? $channel->channel_id : '');
        $listed = collect($servers)->contains(function ($server) use ($selected) {
            return isset($server['channels'][$selected]);
        });
        $selected_role = old('ping_role_id', $channel ? $channel->ping_role_id : '');
        $role_listed = collect($servers)->contains(function ($server) use ($selected_role) {
            return isset($server['roles'][$selected_role]);
        });
        // An unticked checkbox is missing from the old input.
        $delete_closed = session()->hasOldInput() ? old('delete_closed') : ($channel && $channel->delete_after_days);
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
                    {{ __('Some messages could not be sent to or from Discord on :date.', ['date' => App\User::dateFormat($channel->last_error_at)]) }}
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
                            @foreach ($servers as $name => $server)
                                <optgroup label="{{ $name }}">
                                    @foreach ($server['channels'] as $id => $channel_name)
                                        <option value="{{ $id }}" @if ((string) $id === (string) $selected) selected @endif>#{{ $channel_name }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        @include('partials/field_error', ['field' => 'channel_id'])
                        <p class="form-help">{{ __('Each ticket in this mailbox will get its own private thread in this channel. Two mailboxes cannot share a channel.') }}</p>
                    </div>
                </div>

                <div class="form-group{{ $errors->has('ping_role_id') ? ' has-error' : '' }}">
                    <label for="ping_role_id" class="col-sm-2 control-label">{{ __('Ping for Unassigned Tickets') }}</label>
                    <div class="col-sm-6">
                        <select id="ping_role_id" name="ping_role_id" class="form-control input-sized">
                            <option value="">{{ __('Nobody') }}</option>
                            @if ($channel && $channel->ping_role_id && !$role_listed && $selected_role == $channel->ping_role_id)
                                <option value="{{ $channel->ping_role_id }}" selected>{{ '@'.$channel->ping_role_name }}</option>
                            @endif
                            @foreach ($servers as $name => $server)
                                <optgroup label="{{ $name }}">
                                    @foreach ($server['roles'] as $id => $role_name)
                                        <option value="{{ $id }}" @if ((string) $id === (string) $selected_role) selected @endif>{{ '@'.$role_name }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        @include('partials/field_error', ['field' => 'ping_role_id'])
                        <p class="form-help">{{ __('This Discord role is pinged when a customer writes in a ticket that nobody is assigned to. A ping also adds the role\'s members to the ticket\'s thread, so only choose a role for staff.') }}</p>
                    </div>
                </div>

                <div class="form-group{{ $errors->has('delete_after_days') ? ' has-error' : '' }}">
                    <label for="delete_closed" class="col-sm-2 control-label">{{ __('Delete Closed Threads After') }}</label>
                    <div class="col-sm-6">
                        <div class="input-group input-sized">
                            <span class="input-group-addon">
                                <input type="checkbox" id="delete_closed" name="delete_closed" value="1" @if ($delete_closed) checked @endif>
                            </span>
                            <input id="delete_after_days" type="number" min="1" max="3650" name="delete_after_days" class="form-control" aria-label="{{ __('Days') }}" value="{{ old('delete_after_days', $channel ? $channel->delete_after_days : '') }}" @if ($delete_closed) required @else disabled @endif>
                            <span class="input-group-addon">{{ __('days') }}</span>
                        </div>
                        @include('partials/field_error', ['field' => 'delete_after_days'])
                        <p class="form-help">{{ __('Deletes a ticket\'s Discord thread once the ticket has been closed this long without a reply. This includes tickets that are already closed, and cannot be undone in Discord. The ticket stays in FreeScout.') }}</p>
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

            @if ($channel)
                <h3 class="subheader">{{ __('Tickets From Discord') }}</h3>
                <p>{{ __('Post a message with an "Open a ticket" button in #:channel. Customers confirm their email address once, then talk to you in a private thread.', ['channel' => $channel->channel_name]) }}</p>
                <p>{{ __('In Discord, customers need the View Channel, Read Message History, Send Messages in Threads and Attach Files permissions in that channel. Never give them Manage Threads, which shows every ticket.') }}</p>
                <form method="POST" action="{{ route('discordintegration.mailbox.button', ['id' => $mailbox->id]) }}">
                    {{ csrf_field() }}
                    <button type="submit" class="btn btn-default">{{ __('Post the button') }}</button>
                </form>
            @endif
        @endif
    </div>
@endsection

@section('javascript')
    @parent
    $('#delete_closed').change(function() {
        $('#delete_after_days').prop({disabled: !this.checked, required: this.checked});
        if (this.checked) {
            $('#delete_after_days').focus();
        }
    });
@endsection
