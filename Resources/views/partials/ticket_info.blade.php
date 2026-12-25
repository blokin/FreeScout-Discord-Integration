<div class="alert alert-info margin-top-10 margin-bottom-0">
    @if ($owner->email_replies)
        {{ __('This customer opened the ticket from Discord. Replies go to Discord and to their email.') }}
    @else
        {{ __('This customer opened the ticket from Discord. Replies go to Discord only, because they chose not to get emails.') }}
    @endif
</div>
