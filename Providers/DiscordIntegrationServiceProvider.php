<?php

namespace Modules\DiscordIntegration\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\DiscordIntegration\Console\SyncMessages;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Entities\CustomerAccount;
use Modules\DiscordIntegration\Entities\Message;
use Modules\DiscordIntegration\Entities\Participant;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Jobs\UpdateThread;
use Modules\DiscordIntegration\Services\Outbox;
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

        $this->sendTicketsToDiscord();
        $this->receiveMessages();
        $this->limitEmails();
        $this->followCustomers();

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

    protected function sendTicketsToDiscord()
    {
        // Staff actions are the ones that run after the "Undo" period has passed. Private notes have
        // their own action, which is left out on purpose.
        $actions = [
            'conversation.created_by_customer',
            'conversation.customer_replied',
            'conversation.created_by_user',
            'conversation.user_replied',
        ];
        foreach ($actions as $action) {
            \Eventy::addAction($action, function ($conversation, $thread) {
                Outbox::add($conversation, $thread);
            }, 20, 2);
        }

        foreach (['conversation.status_changed', 'conversation.state_changed', 'conversation.subject_changed'] as $action) {
            \Eventy::addAction($action, function ($conversation) {
                UpdateThread::refresh($conversation);
            });
        }

        \Eventy::addAction('conversation.deleting', function ($conversation) {
            Ticket::where('conversation_id', $conversation->id)->delete();
            Message::where('conversation_id', $conversation->id)->delete();
            Participant::where('conversation_id', $conversation->id)->delete();
        });
    }

    protected function receiveMessages()
    {
        $this->commands([SyncMessages::class]);

        \Eventy::addFilter('schedule', function ($schedule) {
            // If a run is killed, the next one may start after 10 minutes.
            $schedule->command('discordintegration:sync')->everyMinute()->withoutOverlapping(10);

            return $schedule;
        });
    }

    /**
     * Customers who open a ticket from Discord choose whether they also get replies by email.
     */
    protected function limitEmails()
    {
        \Eventy::addFilter('conversation.skip_send_reply_to_customer', function ($skip, $conversation) {
            $owner = $skip ? null : Participant::owner($conversation);
            // People in CC are not in Discord, so they still need the email.
            if (!$owner || $conversation->getCcArray() || $conversation->getBccArray()) {
                return $skip;
            }

            return !$owner->email_replies;
        }, 20, 2);

        // The customer already sees their ticket in Discord, so they don't need "we got your message".
        \Eventy::addFilter('autoreply.should_send', function ($send) {
            return $send && !Outbox::isPaused();
        });

        \Eventy::addAction('conversation.after_subject_block', function ($conversation) {
            $owner = Participant::owner($conversation);
            if ($owner) {
                echo view('discordintegration::partials/ticket_info', ['owner' => $owner])->render();
            }
        });
    }

    protected function followCustomers()
    {
        \Eventy::addAction('customer.merged', function ($customer, $merged) {
            CustomerAccount::where('customer_id', $merged->id)->update(['customer_id' => $customer->id]);
            Participant::where('customer_id', $merged->id)->update(['customer_id' => $customer->id]);
        }, 20, 2);

        \Eventy::addAction('customer.deleting', function ($customer) {
            CustomerAccount::where('customer_id', $customer->id)->delete();
            Participant::where('customer_id', $customer->id)->delete();
        });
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
