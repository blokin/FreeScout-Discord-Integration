@extends('emails/user/layouts/system')

@section('content')
    <p style="color:#72808e;font:400 16px/26px 'Helvetica Neue',Helvetica,Arial,sans-serif;padding:0">
        {{ __('The Discord user :name wants to open a support ticket with :mailbox and gave this email address.', ['name' => $ticket_request->discord_name, 'mailbox' => $ticket_request->mailbox->name]) }}
        <br/><br/>
        {{ __('If this was you, confirm it here within 24 hours:') }}
        <br/>
        <a href="{{ $ticket_request->url() }}">{{ __('Confirm my email address') }}</a>
        <br/><br/>
        {{ __('If this was not you, ignore this email and nothing will happen.') }}
    </p>
@endsection
