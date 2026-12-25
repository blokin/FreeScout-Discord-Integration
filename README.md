# Discord Integration for FreeScout

Two-way Discord integration for FreeScout: open, reply to and manage support tickets from private Discord threads.

- Every ticket gets its own private thread in the Discord channel you choose for its mailbox. Only staff and the ticket's customer can see it.
- Staff read and answer tickets from Discord. Replies reach the customer as usual, by email or in Discord.
- Customers open tickets with a button and a short form, after confirming their email address once.
- Staff change the status, assign tickets and add customers from Discord.
- Attachments go both ways.
- Private notes never go to Discord.

![The Discord page of a mailbox in FreeScout, with the channel, the role to ping, and when to delete closed threads](docs/mailbox.png)

## Requirements

- FreeScout 1.8.256 or later, on a public HTTPS address
- The `sodium` PHP extension
- FreeScout's scheduled job (`schedule:run`) running every minute

## Install

1. Download `DiscordIntegration.zip` from the [latest release](https://github.com/blokin/FreeScout-Discord-Integration/releases/latest).
2. Extract it into FreeScout's `Modules` folder, so that you get `Modules/DiscordIntegration`.
3. In FreeScout, open **Manage > Modules** and activate **Discord Integration**.

## Set up the Discord bot

Keep **Manage > Settings > Discord** open in FreeScout while you do this.

1. In the [Discord Developer Portal](https://discord.com/developers/applications), create a **New Application**. Its name is what people will see in Discord.
2. On **General Information**, copy the **Application ID** and **Public Key** into FreeScout.
3. On **OAuth2**, copy the **Client Secret** into FreeScout (you may need to reset it to see it).
4. On **Bot**, reset the token and copy the new **Token** into FreeScout. Turn on **Message Content Intent** and save.
5. In FreeScout, click **Save**.
6. Copy FreeScout's **Redirect URL** into **OAuth2 > Redirects** in Discord, and save.
7. Copy FreeScout's **Interactions Endpoint URL** into **General Information** in Discord, and save. Discord tests the address straight away.
8. In FreeScout, click **Add to a Discord server**, then **Test connection and add commands**.
9. Open a mailbox's settings, choose **Discord**, and pick a regular text channel. FreeScout tells you if the bot is missing any permissions there.

![The Discord settings in FreeScout](docs/settings.png)

Never put the bot token or client secret in a Discord message, GitHub issue or commit. FreeScout stores both encrypted.

## Link staff accounts

Staff type `/login` in Discord and follow the private link, or open **Discord** in their FreeScout profile menu. They log in to FreeScout as usual and approve the link on Discord's own page, so nobody types a password into Discord. `/logout` removes the link.

By default Discord only shows these commands to people with the **Manage Threads** permission. Anyone with that permission can read every private thread in the channel, so give it only to staff.

If you deny permissions to **@everyone** in a ticket channel, allow **View Channel**, **Send Messages in Threads**, **Manage Threads** and **Use Application Commands** there for your staff role. Otherwise only server administrators can see the tickets and use the commands.

## What appears in Discord

- Each new ticket gets a private thread in its mailbox's channel, named after the ticket's number and subject. An older ticket gets one the next time someone replies to it.
- Customer messages and staff replies are posted there. A staff reply appears about 15 seconds after it is sent, once FreeScout's **Undo** option has expired.
- Private notes, drafts and spam are never sent.
- Staff replies use the sender name that customers see in emails, set under **From Name** in the mailbox's settings.
- Staff who linked their account and have access to the mailbox are added to the thread. Anyone with **Manage Threads** can also find it in the channel's thread list.
- The staff member a ticket is assigned to is pinged for every message in it, except their own.
- While a ticket is unassigned, customer messages ping the role chosen on the mailbox's **Discord** page, if any. Discord adds the role's members to the thread, so only choose a role for staff. The role needs **Allow anyone to @mention this role** turned on in Discord, and fewer than 100 members.

If Discord can't be reached, FreeScout keeps trying for about a day. Other problems, such as a missing permission, are shown on the mailbox's **Discord** page.

## Let customers open tickets

1. In Discord, allow customers to use **View Channel**, **Read Message History**, **Send Messages in Threads** and **Attach Files** in the mailbox's channel. Without Attach Files, they can't send screenshots. You can turn off **Send Messages** and creating threads. Never give customers **Manage Threads**, because it shows every ticket.
2. On the mailbox's **Discord** page in FreeScout, click **Post the button**. This needs the Interactions Endpoint URL to be saved in Discord.

How it works for a customer:

- They press **Open a ticket** and fill in a form. The first time, they also enter an email address and get a link to confirm it, which works for 24 hours. The ticket opens after they confirm.
- The confirmed address links their Discord account to the FreeScout customer with that address. A new customer is created if there is none.
- They are added to a private thread for the ticket. They only see tickets that they opened from Discord, not ones that they sent by email.
- What they write there is added to the ticket within about a minute, and pings the assigned staff member or the mailbox's role. Replies from FreeScout ping the customer.
- They choose whether to get replies by email too, and can change that with the button in the thread. FreeScout shows staff which one applies. A reply with someone in CC is always emailed.
- FreeScout's auto reply is not sent for these tickets.
- To limit abuse, a customer can open 5 tickets an hour, and 3 confirmations a day can be requested per Discord account and per email address.

FreeScout also notifies staff about customers' Discord messages, by email or in the browser, following each person's own notification settings.

A staff member who opens a ticket this way is the customer of that ticket, so what they write there is not sent as a staff reply.

## Manage tickets from Discord

Staff use these commands inside a ticket's thread. Only they see the answers.

| Command | What it does |
| --- | --- |
| `/status` | Makes the ticket Active, Pending or Closed. The buttons at the top of a new thread do the same. |
| `/assign` | Assigns the ticket to you, or to the person you choose |
| `/unassign` | Removes the assignee |
| `/add-customer` | Lets someone read the whole thread and answer as a customer. Use it for tickets that came in by email. |
| `/remove-customer` | Takes that access away again |

Only people who linked their FreeScout account and can access the mailbox can use them.

- The thread's name starts with the ticket's status, wherever it was changed. Discord limits how often a thread can be renamed, so this can take up to 10 minutes. Spam is shown as closed.
- Closing a ticket archives its thread. When the customer writes again, both open again.
- To keep Discord tidy, tick **Delete Closed Threads After** on the mailbox's **Discord** page and enter a number of days. A thread is then deleted once its ticket has been closed for that long without a reply. The ticket and all its messages stay in FreeScout. If the ticket is reopened later, for example by an email, its next message starts a new thread with the same people. Earlier messages are not copied there.
- Someone added with `/add-customer` who never confirmed an email address writes as the ticket's own customer.

## Attachments

- Files go both ways. From FreeScout, each file can be up to 10 MB. From Discord, one message's files can be up to FreeScout's limit for emails, 20 MB by default. The bot names any file that was too large.
- Pictures inside an email are only sent to Discord from 20 KB, to leave out logos in signatures.

## Reply from Discord

Whatever linked staff write in a ticket's thread is sent to the customer as a reply, by email unless the customer opened the ticket from Discord and turned emails off. **Treat the thread like the reply box, not like a private chat.** For internal comments, use a note in FreeScout.

- Replies reach FreeScout within about a minute. The bot then adds a ✅ to the message.
- A reply uses the mailbox's **Status After Replying** and **Default Assignee** settings.
- Messages from people who haven't linked an account, or can't access the mailbox, are not sent. The bot tells them why.
- Editing or deleting a message in Discord does not change what was sent.

## Update

When there is a new version, **Manage > Modules** shows an update button. Your settings are kept.

To update by hand instead, deactivate the module, replace the files in `Modules/DiscordIntegration` with the ones from the new release, and activate it again. Activating it also updates the database.

After either one, click **Test connection and add commands** under **Manage > Settings > Discord**, in case there are new commands.

## Tests

The tests run inside a FreeScout copy that has its development packages, a test database, and this module installed and active:

```
vendor/bin/phpunit Modules/DiscordIntegration/Tests
```

## License

[AGPL-3.0](LICENSE)
