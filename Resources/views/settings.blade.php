@php
    // Laravel reads dots in names as nested arrays, so values are looked up directly.
    $value = function ($name) use ($settings) {
        return $settings['discordintegration.'.$name];
    };
    $permissions = \Modules\DiscordIntegration\Services\Permissions::required();
    $last_requests = \Modules\DiscordIntegration\Services\LastRequest::all();
@endphp
<form class="form-horizontal margin-top margin-bottom" method="POST" action="">
    {{ csrf_field() }}

    <h3 class="subheader">{{ __('Discord Application') }}</h3>

    <div class="form-group">
        <div class="col-sm-6 col-sm-offset-2">
            <p class="text-help">{!! __('Copy these from your application in the :link.', ['link' => '<a href="https://discord.com/developers/applications" target="_blank" rel="noopener">Discord Developer Portal</a>']) !!}</p>
        </div>
    </div>

    <div class="form-group">
        <label for="dt_application_id" class="col-sm-2 control-label">{{ __('Application ID') }}</label>
        <div class="col-sm-6">
            <input id="dt_application_id" type="text" class="form-control input-sized" name="settings[discordintegration.application_id]" value="{{ $value('application_id') }}" pattern="\d{17,20}" title="{{ __('A number of 17 to 20 digits') }}">
        </div>
    </div>

    <div class="form-group">
        <label for="dt_public_key" class="col-sm-2 control-label">{{ __('Public Key') }}</label>
        <div class="col-sm-6">
            <input id="dt_public_key" type="text" class="form-control input-sized" name="settings[discordintegration.public_key]" value="{{ $value('public_key') }}" pattern="[0-9a-fA-F]{64}" title="{{ __('64 letters and digits') }}">
        </div>
    </div>

    <div class="form-group">
        <label for="dt_client_secret" class="col-sm-2 control-label">{{ __('Client Secret') }}</label>
        <div class="col-sm-6">
            <input id="dt_client_secret" type="password" class="form-control input-sized" name="settings[discordintegration.client_secret]" value="{{ \Helper::safePassword($value('client_secret')) }}" autocomplete="new-password">
            <p class="form-help">{{ __('From the OAuth2 page. Lets staff link their accounts.') }}</p>
        </div>
    </div>

    <div class="form-group">
        <label for="dt_bot_token" class="col-sm-2 control-label">{{ __('Bot Token') }}</label>
        <div class="col-sm-6">
            <input id="dt_bot_token" type="password" class="form-control input-sized" name="settings[discordintegration.bot_token]" value="{{ \Helper::safePassword($value('bot_token')) }}" autocomplete="new-password">
            <p class="form-help">{{ __('From the Bot page. Keep it secret: anyone who has it controls your bot.') }}</p>
        </div>
    </div>

    <div class="form-group">
        <div class="col-sm-6 col-sm-offset-2">
            <button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
        </div>
    </div>

    <h3 class="subheader">{{ __('Copy to Discord') }}</h3>

    <div class="form-group">
        <label for="dt_interactions" class="col-sm-2 control-label">{{ __('Interactions Endpoint URL') }}</label>
        <div class="col-sm-6">
            <input id="dt_interactions" type="text" class="form-control" readonly value="{{ route('discordintegration.interactions') }}">
            <p class="form-help">{{ __('For the General Information page. Save the public key above first, because Discord tests this address when you save it.') }}</p>
            @if ($last_requests)
                <p class="form-help">{{ __('Latest requests received:') }}</p>
                <ul class="form-help" id="dt_last_requests">
                    @foreach ($last_requests as $last)
                        <li>{{ App\User::dateFormat($last['time'], 'M j, H:i:s') }}: {{ $last['result'] }} ({{ $last['agent'] }})</li>
                    @endforeach
                </ul>
            @else
                <p class="form-help">{{ __('No requests received yet.') }}</p>
            @endif
        </div>
    </div>

    <div class="form-group">
        <label for="dt_redirect" class="col-sm-2 control-label">{{ __('Redirect URL') }}</label>
        <div class="col-sm-6">
            <input id="dt_redirect" type="text" class="form-control" readonly value="{{ route('discordintegration.account.callback') }}">
            <p class="form-help">{{ __('For the OAuth2 page, under Redirects.') }}</p>
        </div>
    </div>

    @if ($value('application_id'))
        <div class="form-group">
            <label class="col-sm-2 control-label">{{ __('Add the Bot') }}</label>
            <div class="col-sm-6">
                <a class="btn btn-default" target="_blank" rel="noopener" href="https://discord.com/oauth2/authorize?{{ http_build_query(['client_id' => $value('application_id'), 'scope' => 'bot applications.commands', 'permissions' => $permissions]) }}">{{ __('Add to a Discord server') }}</a>
            </div>
        </div>
    @endif
</form>

@if ($value('application_id') && $value('bot_token'))
    <form class="form-horizontal margin-bottom" method="POST" action="{{ route('discordintegration.check') }}">
        {{ csrf_field() }}
        <div class="form-group">
            <label class="col-sm-2 control-label">{{ __('Finish') }}</label>
            <div class="col-sm-6">
                <button type="submit" class="btn btn-default">{{ __('Test connection and add commands') }}</button>
                <p class="form-help">{{ __('Then open a mailbox, choose Discord in its settings menu, and pick a channel.') }}</p>
            </div>
        </div>
    </form>
@endif
