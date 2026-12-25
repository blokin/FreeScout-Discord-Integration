@extends('layouts.app')

@section('title', __('Confirm your support ticket'))

@section('content')
    <div class="container">
        <div class="row">
            <div class="col-md-8 col-md-offset-2">
                <div class="panel panel-default panel-wizard">
                    <div class="panel-body">
                        @if ($done)
                            <h4>{{ __('Your ticket is open') }}</h4>
                            <p>{{ __('Go back to Discord. You will be added to a private thread for your ticket in a moment.') }}</p>
                        @elseif (!$ticket_request)
                            <h4>{{ __('This link no longer works') }}</h4>
                            <p>{{ __('It has expired or was already used. If your ticket is not in Discord, open a new one there.') }}</p>
                        @else
                            <h4>{{ __('Is this your Discord account?') }}</h4>
                            <p>{{ __('The Discord user :name wants to open a ticket as :email.', ['name' => $ticket_request->discord_name, 'email' => $ticket_request->email]) }}</p>
                            <p>{{ __('Subject') }}: <strong>{{ $ticket_request->subject }}</strong></p>
                            <p>{{ __('Only confirm if you are :name. That Discord account will be linked to your email address.', ['name' => $ticket_request->discord_name]) }}</p>
                            <form method="POST" action="">
                                {{ csrf_field() }}
                                <button type="submit" class="btn btn-primary">{{ __('Yes, open my ticket') }}</button>
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
