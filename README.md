# Draw Together

A browser-based drawing and guessing game using PHP and MariaDB. The host can add players sharing a tablet, and other players can join on their own devices. The TV gets a separate display that never shows the word until the turn ends.

## Requirements

- PHP 8.5 with `pdo_mysql`, `mbstring`, `json` and `openssl` extensions.
- MariaDB with InnoDB and the ability to create tables.
- HTTPS in production; an Android tablet and a modern browser for drawing.
- A compatible presentation device, a registered Google Cast receiver, or a TV with a browser for the separate display.

## Installation

1. Copy the application into the web directory served at `/pictionary/`, including the `icons/` directory.
2. Create a MariaDB database and user, grant that user access to the database, and import the schema:

   ```sh
   mariadb -u pictionary -p pictionary < schema.sql
   ```

3. Copy `config.example.php` **outside the web-served directory**, make it readable by PHP but not by other users, and edit its database settings. Set the PHP environment variable `PICTIONARY_CONFIG` to the absolute path of this file. Configure the environment variable in your web server or PHP-FPM pool; the exact method depends on your host.
4. Open `https://games.awarner.co.uk/pictionary/`. Check PHP's error log if the server reports a configuration or database error. Do not serve the configuration file or database credentials publicly.

For local development, set `PICTIONARY_CONFIG` and run `php -S 127.0.0.1:8000` from the application directory. The Presentation API and Google Cast generally require HTTPS outside localhost.

### Upgrading an existing installation

Back up the database and finish any games in progress before upgrading. Run each migration **once**, in order: [`001-player-management.sql`](migrations/001-player-management.sql), [`002-shared-devices.sql`](migrations/002-shared-devices.sql), then [`003-room-expiry.sql`](migrations/003-room-expiry.sql), skipping those already applied. In DirectAdmin, open phpMyAdmin, select the existing Pictionary database, and run each file's statements in the SQL tab. Apply the migrations before deploying the updated PHP files. Do not re-import `schema.sql` into an existing installation. New installations use `schema.sql` and do not need these migrations.

The fill and shape tools do not require a database migration. Refresh all player and TV pages after deploying the update so every device uses the updated drawing renderer.

Interface icons are local [Lucide](https://lucide.dev/) SVGs in `icons/`, loaded as CSS masks to inherit the interface colours. No icon library or CDN is needed. Their licence and attribution are included in [`icons/LICENSE`](icons/LICENSE).

The database stores rooms, player names, scores, answers and drawing strokes. Room codes permit anyone with the code to see the public display and, before the game starts, join the room. Keep codes private if needed. No accounts are required; host and player credentials stay in browser local storage. Clearing site data or using **Leave this device** loses that device's identity, including host control. Reopening on the same device retains it.

### Automatic room cleanup

Rooms expire after seven days without successful player or TV activity, including display polling. Leaving a player page or TV display open keeps its room active. Activity timestamps are refreshed at most once a minute to avoid a database write for every drawing poll. Failed requests do not extend a room's lifetime.

Expired rooms and their players, devices, scores, transfer requests and drawings are deleted automatically in batches of up to 25 when a room is created and on approximately 1% of other API requests. No cron job is required. With no site traffic, physical deletion waits until requests resume, but expired rooms cannot be reopened. Player and TV pages return to their join screens when their room has expired. Existing rooms get a full seven-day grace period when migration `003-room-expiry.sql` is applied.

## Playing

1. Create a room and choose **Timed guessing** or **Full manual**, plus the number of drawing turns each player gets. In the waiting room, use the share icon beside **Players are joining** to send an invitation; the link fills in the room code so the recipient can enter their name and join. If sharing is unavailable, the link is copied or shown for manual copying. Anyone with the link can join while the game is in the waiting room. A device already in another room must leave it first, losing its existing device and host access. Each joined device can add people who will share it. Start when everyone is ready; new players cannot join during a game. The drawing order is shuffled at the start of each game and repeats for each lap.
2. Before a turn on a shared device, pass it to the named drawer and let them press **I'm ready**. The word and suggestions stay hidden until then. Each drawer privately chooses a suggestion or types their own word and draws without writing the answer. Use the **Brush**, **Fill area**, **Rectangle** or **Ellipse** buttons on the right of the toolbar; the selected tool is highlighted. Tap an area to fill it, or drag to preview a shape and release to place its outline. Shapes use the selected colour and brush width; use the fill tool inside a closed outline to colour it in. The left of the toolbar has 16 compact colour swatches in two rows and a custom colour picker. Other players see a smaller drawing preview beside or above their controls and scores; the drawer and TV retain their larger boards. On narrow screens, swipe across the drawing tools and scroll the game controls to reach everything.
3. In timed mode, the first correct digital guess earns one point, or the host or current drawer can press **Got it** beside a player to award a point for an aloud guess. On a shared device, select the person making a digital guess. Matching ignores case and leading/trailing Unicode whitespace; other differences, including punctuation, must match exactly. A timed-out turn earns no point.
4. In full manual mode, there is no timer and no digital guessing. The host or current drawer presses **Got it** beside the player who guessed correctly, or the host presses **Give up** to end the turn without a point.
5. The answer is revealed between turns. The host advances to the next drawer or final scores. The host can skip a turn if the drawer is unavailable.
6. The final scores celebrate the winner with fireworks that appear in new random positions for each burst; fireworks are hidden when reduced motion is enabled. The host can select **Restart game** to reset scores and return the same room and players to the lobby. Adjust the settings if needed, then start again.

Use **Manage players** to rename people: the host can rename anyone, and a joined device can rename its players. To move an existing player, request the move on the new device; the player approves it on their current device. Anyone holding that shared device can approve its requests, so pass it to the player concerned. The move removes the player from the old device. If a timed drawer moves to a shared device during a turn, the timer and digital guesses pause until they confirm they are ready. If a non-host device has no players left, it leaves the room; a device can join again in the lobby.

The host can kick anyone except the host. A kicked player loses access to that game; if the current drawer is kicked, the turn ends without a point. Future turns skip removed players, and the game ends if fewer than two remain. A kicked player can join again in the lobby using the room code.

Each room supports 2–30 players, 1–50 drawing turns per player and, in timed mode, 1–3600 seconds per turn. There is a limit of 3,000 stroke segments per turn. Player pages poll approximately once a second; the TV display waits 100 ms between requests while drawing and one second between turns. Drawing segments are sent while drawing. Actual delay depends on the network, devices and hosting capacity.

## TV display and casting

The host can open the separate display in three ways:

- **Presentation API:** press **Present to a screen** and choose a compatible device. The display should join the room automatically. Availability and compatibility depend on the Android browser and receiver. If the browser does not support it or the connection fails, use another method.
- **Google Cast:** register a **Custom Web Receiver** with Google and set its receiver URL to `https://games.awarner.co.uk/pictionary/display.html?cast=1`. Put the resulting application ID in `cast_app_id` in the external configuration. Register the Cast device for testing before publishing the receiver, then reload the host page and press **Google Cast**. Google may charge a developer registration fee. See [Google's registration guide](https://developers.google.com/cast/docs/registration) and [Web Sender setup](https://developers.google.com/cast/docs/web_sender).
- **TV browser:** open `https://games.awarner.co.uk/pictionary/display.html` in the TV's browser and enter the room code.

Not every LG or Samsung TV supports the same protocols or Google Cast. The receiver must be able to reach the HTTPS site, and the sender and receiver must meet the chosen protocol's network requirements. The TV display shows the live drawing during a turn, then the answer, scores and next drawer between turns. A disconnection is reported on the tablet; reconnect or use the TV-browser fallback.

## Tests

Use an **isolated test database** with the schema installed. Start the PHP server with the test configuration, then run:

```sh
PICTIONARY_TEST_URL=http://127.0.0.1:8000/api.php php tests/integration.php
```

The integration test creates rooms and leaves them in the test database. For the concurrent-scoring test to exercise parallel requests, use a multi-worker server, for example `PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8000` on platforms that support it.

To also test seven-day expiry, activity tracking and cascading deletion, provide that isolated database's configuration explicitly. This command runs the integration tests followed by the expiry tests and deliberately ages test rooms:

```sh
PICTIONARY_TEST_URL=http://127.0.0.1:8000/api.php \
PICTIONARY_TEST_CONFIG=/absolute/path/to/test-config.php php tests/room-expiry.php
```

An optional browser test requires Python 3, Chromium/Chrome and a matching ChromeDriver:

```sh
PICTIONARY_TEST_BASE_URL=http://127.0.0.1:8000/ \
CHROMEDRIVER=/path/to/chromedriver CHROME_BINARY=/path/to/chrome \
python3 tests/browser.py
```

Browser tests do not establish compatibility with physical Presentation API or Google Cast devices; test those paths with the actual tablet and receiver.
