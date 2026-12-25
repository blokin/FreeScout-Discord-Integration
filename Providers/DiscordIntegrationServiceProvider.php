<?php

namespace Modules\DiscordIntegration\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Services\Settings;

class DiscordIntegrationServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'discordintegration');
        $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', 'discordintegration');

        $this->addSettingsSection();
        $this->addMenuItems();

        // Discord's approval page is opened by submitting a form, which FreeScout's security policy blocks otherwise.
        \Eventy::addFilter('csp.form_action', function ($value) {
            return $value.' https://discord.com';
        });

        \Eventy::addAction('user.deleted', function ($deleted_user) {
            Account::where('user_id', $deleted_user->id)->delete();
        });
    }

    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'discordintegration');
    }

    protected function addSettingsSection()
    {
        \Eventy::addFilter('settings.sections', function ($sections) {
            $sections[Settings::SECTION] = ['title' => 'Discord', 'icon' => 'comment', 'order' => 600];

            return $sections;
        });

        \Eventy::addFilter('settings.section_settings', function ($settings, $section) {
            return $section === Settings::SECTION ? Settings::all() : $settings;
        }, 20, 2);

        \Eventy::addFilter('settings.section_params', function ($params, $section) {
            if ($section !== Settings::SECTION) {
                return $params;
            }

            return [
                'settings' => [
                    'discordintegration.bot_token'     => ['safe_password' => true, 'encrypt' => true],
                    'discordintegration.client_secret' => ['safe_password' => true, 'encrypt' => true],
                ],
            ];
        }, 20, 2);

        \Eventy::addFilter('settings.view', function ($view, $section) {
            return $section === Settings::SECTION ? 'discordintegration::settings' : $view;
        }, 20, 2);
    }

    protected function addMenuItems()
    {
        \Eventy::addAction('mailboxes.settings.menu', function ($mailbox) {
            if (auth()->user()->isAdmin()) {
                echo view('discordintegration::partials/mailbox_menu', ['mailbox' => $mailbox])->render();
            }
        }, 80);

        // Everyone links their own account, so this is not shown on other people's profiles.
        \Eventy::addAction('user.profile.menu.after_profile', function ($user) {
            if ($user->id == auth()->id()) {
                echo view('discordintegration::partials/profile_menu')->render();
            }
        });
    }
}
