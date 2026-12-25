# Discord Integration for FreeScout

Two-way Discord integration for FreeScout: open, reply to and manage support tickets from private Discord threads.

**In development.** So far you can connect a bot, choose a Discord channel for each mailbox, and link staff accounts. Tickets are not sent to Discord yet.

- [x] Bot connection, mailbox channels and staff account linking
- [ ] New tickets and replies appear in private Discord threads (private notes never do)
- [ ] Customers open tickets from Discord, after confirming their email address, and messages sync back to FreeScout
- [ ] Attachments, ticket status, and adding customers to threads

## Requirements

- FreeScout 1.8.256 or later, on a public HTTPS address
- The `sodium` PHP extension
- FreeScout's scheduled job (`schedule:run`) running every minute

## Install

1. Download this repository as a ZIP file and extract it into FreeScout's `Modules` folder.
2. Rename the extracted folder to exactly `DiscordIntegration`.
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

Never put the bot token or client secret in a Discord message, GitHub issue or commit. FreeScout stores both encrypted.

## Link staff accounts

Staff type `/login` in Discord and follow the private link, or open **Discord** in their FreeScout profile menu. They log in to FreeScout as usual and approve the link on Discord's own page, so nobody types a password into Discord. `/logout` removes the link.

By default Discord only shows these commands to people with the **Manage Threads** permission. Anyone with that permission can read every private thread in the channel, so give it only to staff.

## Tests

The tests run inside a FreeScout copy that has its development packages, a test database, and this module installed and active:

```
vendor/bin/phpunit Modules/DiscordIntegration/Tests
```

## License

[AGPL-3.0](LICENSE)
