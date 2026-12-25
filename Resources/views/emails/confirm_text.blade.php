{!! __('The Discord user :name wants to open a support ticket with :mailbox and gave this email address.', ['name' => $ticket_request->discord_name, 'mailbox' => $ticket_request->mailbox->name]) !!}

{!! __('If this was you, confirm it here within 24 hours:') !!}
{!! $ticket_request->url() !!}

{!! __('If this was not you, ignore this email and nothing will happen.') !!}
