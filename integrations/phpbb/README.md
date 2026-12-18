# Sign in to PHPBack with phpBB

The extension uses the session on phpBB 3.3.17 or later in the 3.3 branch. Members can use the login methods already configured in their forum. PHPBack stores the numeric phpBB user ID, so a change of name, email or social sign-in provider still resolves to the same PHPBack account.

## Set up the forum

1. Use phpBB 3.3.17 or later on the 3.3 branch and PHP 8.2 or newer. Unzip `phpback-phpbb-sso.zip` into the phpBB `ext/` directory, which should then contain `leinad4mind/phpbacksso/composer.json`.
2. Generate a shared secret with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`. Set the following variables in the forum's PHP environment and restart the PHP workers if needed. When running PHP-FPM, ensure the pool passes these variables to PHP. Preserve the `Authorization` header on requests to the forum.

   ```dotenv
   PHPBACK_SSO_CALLBACK_URL=https://feedback.example.org/auth/phpbb/callback
   PHPBACK_SSO_CLIENT_SECRET=<generated secret>
   ```

3. In the phpBB ACP, enable **[Leinad4Mind] PHPBack sign-in** under **Customise → Manage extensions**. On the forum confirmation screen, the member sees the account and destination before granting sign-in.

## Set up PHPBack

Apply the normal upgrade migrations. In a ZIP installation set these values in the PHPBack `.env` file, using the same secret and the forum's public base URL. Include the forum directory if it is installed in a subpath.

```dotenv
phpbbsso.forumUrl = https://forum.example.org
phpbbsso.clientSecret = <same generated secret>
```

The forum's callback must match the PHPBack URL exactly, including its subpath and `index.php` if used. If the PHPBack server reaches the forum through a different HTTPS address, set `phpbbsso.exchangeUrl` to that server's full `/app.php/phpback/exchange` URL. The public forum URL still handles the browser sign-in. [Helm settings](../../helm/phpback/README.md#phpbb-sign-in)

The first sign-in provisions a PHPBack member. The forum reports an address as confirmed after it records a self-service activation for that member and the address still matches. Members without a recorded activation can confirm their email in PHPBack before posting. Run the extension migrations when upgrading to 1.3.0 so the forum can record new confirmations.

Resending an activation email from the ACP replaces its key. If the member activates with that replacement key, they can confirm their email in PHPBack.

Someone with an existing PHPBack account can use **Link forum account** in their own profile, then confirm the account shown on return from the forum. The link keeps their existing ideas, votes and local permissions. Administrators confirm with their current PHPBack password. To unlink the forum account, confirm a PHPBack password in the profile. Unlinking ends other PHPBack sessions. Each new forum sign-in checks whether the forum account is active and allowed to sign in. Existing PHPBack sessions follow PHPBack's local rules.

The integration is for one forum database. PHPBack pins the forum's installation ID globally and stores just the numeric forum user ID per member. When moving the same forum to another domain, keep its database and update the URLs.

When upgrading an installation with existing forum links, install the updated extension and apply its phpBB migrations with `php bin/phpbbcli.php db:migrate`. In the **original** forum, run `php bin/phpbbcli.php config:get phpback_board_id`. Set the returned ID as `phpbbsso.expectedBoardId` in the PHPBack `.env` file or `phpbb.expectedBoardId` in Helm. PHPBack uses this pin to preserve the earlier links and persists it once the forum has authenticated. A different forum is refused even if the configured URL or pin changes.

To disable the integration, remove the PHPBack settings and disable the extension in phpBB. PHPBack retains its member accounts and ideas. A member who only signs in through the forum can set a local password from their profile or use email recovery with access to their registered address.

**Before deleting the extension's data in the ACP**, save the original ID with `php bin/phpbbcli.php config:get phpback_board_id`. Deleting the data removes the ID and any recorded email confirmations. To recover the existing links in the **same forum database**, re-enable the extension and restore the original value with `php bin/phpbbcli.php config:set phpback_board_id <original-id>`. Keep the original value pinned in PHPBack.

The forum's maintenance mode and bans on the PHPBack server's IP can block the server-to-server exchange. Keep a working local PHPBack administrator password for use during forum maintenance. If the forum bans the PHPBack server's IP, review that ban in phpBB.

[Local Docker lab](../../docker/lab/README.md#phpbb-sign-in) · Build the extension ZIP with `pwsh -File scripts/build-phpbb-extension.ps1`.
