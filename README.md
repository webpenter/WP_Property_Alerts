# WhatsApp Property Alerts for WordPress

Turn your property site into a notification machine. **WP WhatsApp Property Alerts** messages your visitors, guests and hosts on **WhatsApp** (with an email fallback) when something they care about happens: a price drops, a new listing matches their search, or a booking changes status.

Built for the **Houzez** and **Homey** themes.

> Built by [WebPenter](https://github.com/webpenter).

## Demo

![Preview: a visitor searches and subscribes to alerts from the popup](docs/preview.gif)

**Full walkthrough (1 min 48 s):**

https://github.com/user-attachments/assets/1cd535e6-5b60-4a78-bee1-c958f61882d0

The demo runs on a Homey site: a visitor searches, gets no perfect match, and leaves their WhatsApp number or email in the "Not what you're looking for?" popup to be told when a matching property appears.

## What it sends

| Alert | Theme | Who gets it |
|---|---|---|
| **Price drop** | Houzez, Homey | People who favorited the property, saved searches that match it, and visitors subscribed through the popup |
| **New listing matches a search** | Houzez, Homey | Saved-search owners and popup subscribers whose search matches the new listing |
| **Subscription confirmed** | Both | A visitor who just signed up from the search popup |
| **Reservation request received / approved / booked / declined / cancelled** | Homey | The guest and the host, each with their own message |

## Features

- **"Not what you're looking for?" popup** on search results pages: a visitor leaves their WhatsApp number or email and is told when a matching property appears. No login needed.
- **Accurate matching**: a saved search is replayed through the theme's own search filter, restricted to the one property, so a match is exactly what the visitor would see on the results page.
- **Three delivery methods**
  - **Webhook** to Make, n8n, Zapier or your own server, signed with an HMAC (`X-WPA-Signature`) so you can verify it came from your site.
  - **Meta WhatsApp Cloud API**, sent directly with approved message templates.
  - **Log only**, to test the whole flow without sending anything.
- **Email fallback** for people who gave an email but no WhatsApp number.
- **Consent first**: marketing alerts (price drops, new matches) only go to people who opted in, with a one-click unsubscribe link in every confirmation.
- **Daily cap** per person so nobody gets spammed (default 5 a day).
- **Background queue**: saving a listing never waits on WhatsApp. A one-minute cron sends the queue, and a unique key blocks duplicate alerts.
- **Phone number capture**: E.164 validation, a profile field, a registration field and an `[whatsapp_alert_optin]` shortcode.
- **Editable messages**: change the text of every alert in Settings, using placeholders like `{name}`, `{title}`, `{new_price}` and `{url}`.
- **Delivery log** in wp-admin, plus a test-message button.

## How it works

1. A trigger fires (a property is saved with a lower price, a new listing is published, a Homey reservation changes status). Triggers only add rows to a queue.
2. The matcher works out who should hear about it.
3. Every minute, the queue sends each alert by your chosen method, skipping anyone over their daily cap or without consent.
4. The result of every send is logged.

## Requirements

- WordPress 5.8+ and PHP 7.4+
- Houzez or Homey
- One of: a webhook tool (Make, n8n, Zapier), a Meta WhatsApp Business account with approved templates, or nothing at all for testing in log-only mode

## Setup

1. Click **Code → Download ZIP**.
2. Put the files in a folder called `wp-whatsapp-property-alerts` and zip that folder.
3. In WordPress go to **Plugins → Add New → Upload Plugin**, upload and **Activate**.
4. Open **Settings → WhatsApp Alerts** and choose:

| Setting | What it does |
|---|---|
| Theme mode | Auto-detects Houzez or Homey |
| Delivery | `log` (test), `webhook` or `cloud` (Meta WhatsApp Cloud API) |
| Webhook URL / secret | Where alerts are posted, and the key used to sign them |
| Cloud phone ID / token / language / version | Your Meta WhatsApp Cloud API details |
| Default country code | Used for numbers typed without one |
| Email fallback | Send email when there is no WhatsApp number |
| Require opt-in | Only message people who consented |
| Daily cap | Maximum marketing alerts per person per day |
| Minimum price drop % | Ignore tiny price changes |
| Triggers | Switch each alert type on or off |
| Popup title, text, consent, delay | Wording and timing of the search popup |
| Message texts | Edit each alert's message |

5. Start in **log** mode, press the test button, and check the delivery log. Switch to webhook or cloud when you're happy.

### Using the WhatsApp Cloud API

WhatsApp only allows business-initiated messages through **approved templates**. For each alert, create a template in Meta Business Manager whose body matches the message text, with `{{1}}`, `{{2}}`... in the same order as the placeholders. By default the plugin looks for templates named `wpa_price_drop`, `wpa_new_match`, `wpa_res_booked_guest` and so on; you can rename them in Settings.

### Using a webhook

Each alert is posted as JSON with the event name, site URL, timestamp, recipient (name, phone, email), the ready-to-send message and the raw data. If you set a secret, verify the `X-WPA-Signature` header (HMAC-SHA256 of the raw body).

## Structure

```
wp-whatsapp-property-alerts.php   bootstrap
includes/
  class-wpa-settings.php   admin settings and delivery log
  class-wpa-events.php     alert types, default texts, placeholders
  class-wpa-houzez.php     Houzez triggers
  class-wpa-homey.php      Homey triggers (price drops, new listings, reservations)
  class-wpa-matcher.php    who should hear about a property
  class-wpa-alerts.php     builds the audience and queues alerts
  class-wpa-queue.php      queue, cron sender, daily cap, de-duplication
  class-wpa-sender.php     webhook, Meta Cloud API and email delivery
  class-wpa-popup.php      search popup, subscribe and unsubscribe
  class-wpa-phone.php      number capture and validation
  class-wpa-db.php         database tables
assets/                    popup and opt-in CSS and JS
```

## License

MIT. See [LICENSE](LICENSE).
