# Outbound Webhooks (n8n / Zapier / Make)

Event Hub can POST every new RSVP to a webhook URL as JSON. A ready-to-import
n8n workflow lives at [`docs/n8n-event-hub-rsvp.json`](n8n-event-hub-rsvp.json):
it receives the RSVP, appends a row to Google Sheets, and sends a confirmation
email through Gmail.

## 1. Enable the webhook in WordPress

**Event Hub → Settings → Webhooks**

- **Webhook URL** — the full `http://` or `https://` destination (e.g. an n8n
  Webhook node). Leave empty to disable. For a local n8n instance use the test
  URL while building, and the production URL once the workflow is active.
- **Signing secret** — optional. When set, every request carries an
  `X-Event-Hub-Signature` header so the receiver can verify the body came from
  this site (see [Verifying the signature](#verifying-the-signature)).

## 2. Payload

`POST` with `Content-Type: application/json`:

```json
{
  "event": "rsvp.created",
  "event_id": 101,
  "event_name": "WordPress Meetup",
  "rsvp_id": 12,
  "name": "Rahim",
  "email": "rahim@example.com",
  "rsvp_status": "going",
  "guests": 1,
  "created_at": "2026-12-18T10:00:00+06:00",
  "site_url": "https://example.com/",
  "phone": "+8801700000000",
  "note": "Vegetarian meal"
}
```

- `rsvp_status` is the plugin's stored status: `going` or `waitlist`.
- `phone` and `note` are present only when the attendee supplied them.
- The manage token and its hash are **never** sent — the automation endpoint
  cannot cancel an attendee's booking.
- Filter the payload in PHP with `event_hub_webhook_payload` (receives
  `$payload`, `$rsvp`, `$event_id`).

## 3. Request headers

| Header                 | Value                                                        |
| ---------------------- | ------------------------------------------------------------ |
| `Content-Type`         | `application/json`                                           |
| `User-Agent`           | `EventHub/<version>`                                         |
| `X-Event-Hub-Event`    | `rsvp.created`                                               |
| `X-Event-Hub-Delivery` | UUID, stable across retries                                  |
| `X-Event-Hub-Signature`| `sha256=<hex HMAC-SHA256 of the raw body>` (only with secret)|

### Verifying the signature

```php
$raw_body  = file_get_contents( 'php://input' );
$expected  = 'sha256=' . hash_hmac( 'sha256', $raw_body, YOUR_SIGNING_SECRET );
$provided  = $_SERVER['HTTP_X_EVENT_HUB_SIGNATURE'] ?? '';

if ( ! hash_equals( $expected, $provided ) ) {
	http_response_code( 401 );
	exit;
}
```

In n8n, a **Code** node placed right after the Webhook node can do the same
check against the signing secret (use `hash_hmac` from the `crypto` module and
compare with `crypto.timingSafeEqual`), then throw on mismatch.

## 4. Delivery semantics

- **Asynchronous** — the RSVP hook only schedules a WP-Cron event; the RSVP
  response never waits on the endpoint. A dead n8n instance cannot fail or slow
  down an attendee's registration.
- **Retries** — up to 4 attempts per RSVP (initial try + retries after 1 min,
  5 min, and 15 min). Any 2xx response counts as delivered.
- **Timeout** — 5 seconds per attempt.
- **Privacy** — failures are logged (`error_log`) with delivery ID, attempt and
  HTTP status only; the payload (attendee name/email) is never written to the
  log.
- **WP-Cron** — delivery depends on WP-Cron. If `DISABLE_WP_CRON` is set, run
  the system cron (`wp cron event run --due-now` or a request to
  `wp-cron.php`). Pending deliveries are cleared on plugin deactivation.

## 5. n8n quickstart (local)

1. Start n8n (Node.js 22+):

   ```bash
   npx n8n
   ```

   Open <http://localhost:5678>.

2. **Workflows → Import from File** and pick `docs/n8n-event-hub-rsvp.json`.

3. Configure the nodes:
   - **Normalize Fields** — maps the webhook body (`$json.body.*`) to flat
     fields used by the downstream nodes.
   - **Append RSVP to Google Sheets** — connect a Google Sheets credential, set
     the spreadsheet ID and the sheet name (`RSVPs` by default), and create a
     header row matching the mapped column names.
   - **Send Confirmation Email** — connect a Gmail credential.

   > **Check the Webhook node's `Path`.** It must read `event-hub-rsvp`. Some
   > n8n versions regenerate the path (to a UUID) when a workflow is imported;
   > if the node shows a UUID instead, replace it with `event-hub-rsvp` and
   > save. The URL WordPress must call is exactly the **Test URL** /
   > **Production URL** shown inside this node — a mismatched path returns
   > `404 webhook not registered` and no execution is created.

4. Open the **Webhook** node:
   - Test URL while building (click **Listen for test event**):
     `http://localhost:5678/webhook-test/event-hub-rsvp`
   - Production URL (after **Active** toggle is on):
     `http://localhost:5678/webhook/event-hub-rsvp`

5. Paste the URL into **Event Hub → Settings → Webhooks** and save.

6. Submit a test RSVP on an event page. If the workflow is active, the row is
   appended and the email is sent. Also confirm the delivery in
   **WP Admin → Tools → Site Health → Info → Cron** or by watching the n8n
   execution list.

### Testing without Google credentials

`Node does not have any credentials set` from the Google Sheets / Gmail nodes
is expected on a fresh n8n install and does not mean the webhook failed — the
**Webhook** and **Normalize Fields** nodes already have the payload. To verify
the pipeline before setting up OAuth, deactivate (or delete) the two Google
nodes: right-click each node → **Deactivate**, then run the test again. The
execution should finish green with the normalized fields as output.

### Google credentials on self-hosted n8n

n8n Cloud ships a Google OAuth app; a locally self-hosted n8n does not. You
need your own OAuth client:

1. <https://console.cloud.google.com> → create/select a project.
2. **APIs & Services → Library**: enable **Google Sheets API** and **Gmail API**.
3. **OAuth consent screen**: External, add your Google account as a test user.
4. **Credentials → Create credentials → OAuth client ID → Web application**.
   Add the redirect URI n8n shows in the credential dialog, normally
   `http://localhost:5678/rest/oauth2-credential/callback`.
5. In n8n, create a **Google Sheets OAuth2 API** credential (and a **Gmail
   OAuth2 API** credential) with that Client ID/Secret, then **Sign in with
   Google**.

For the Sheets node, create a spreadsheet with a `RSVPs` tab and a header row:
`event`, `event_id`, `rsvp_id`, `event_name`, `name`, `email`, `rsvp_status`,
`guests`, `created_at`, `site_url`.

### Reaching local n8n from WordPress

The n8n webhook URL must be reachable **from the WordPress server**:

- **WordPress and n8n on the same machine** (e.g. LocalWP): use
  `http://localhost:5678/...` — but note LocalWP/WordPress may resolve
  `localhost` to IPv6 (`::1`) or reach a different network namespace; if
  delivery fails, use `http://127.0.0.1:5678/...`.
- **WordPress hosted elsewhere**: either deploy n8n to a VPS, or expose local
  n8n through a tunnel:

  ```bash
  cloudflared tunnel --url http://localhost:5678
  ```

  and use the generated `https://<random>.trycloudflare.com/webhook/event-hub-rsvp`
  URL. The production webhook path is `/webhook/<path>`; the test path
  (`/webhook-test/<path>`) only listens while the editor is waiting for a test
  event, so configure the production URL for real RSVPs.
