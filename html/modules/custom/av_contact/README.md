# AV Contact

A contact form that emails the site owner. It stores nothing: no entity, no
copy of the message, and no message text in the log. It is shown at
`/contact`, as the "Contact form" block, and from Twig with
`av_contact_form()`.

## Settings

- `$settings['av_contact_recipient']`: where messages go. On Upsun, set the
  project variable `drupalsettings:av_contact_recipient`, which
  `settings.platformsh.php` turns into this setting. Without it the form is
  still shown, but refuses every message and logs a warning. There is no
  fallback address: the repository is public, so the address never goes in
  code or config.
- The mail is sent from the site's own address (`system.site` `mail`). On
  Upsun, set it with the variable `drupalconfig:system.site:mail`. The
  visitor's address is the Reply-To.

## Spam checks

All checks run on the site, without cookies or third parties, so a page that
shows the form stays in the page cache. A refused message gets the same calm
message whichever check failed, and a log entry without its content.

- **Honeypot:** the `homepage` field is hidden from people and screen readers
  and can't be focused. Bots that fill in every field fill it in.
- **Minimum time:** `js/contact.js` sends how many seconds the form was open
  (measured in the browser, so a cached page and the visitor's clock don't
  matter). Fewer than 4 seconds, or no value, is refused. The form therefore
  needs JavaScript, and says so to visitors without it.
- **Link limit:** more than 2 links in the message is refused.
- **Flood control:** at most 3 messages per hour per IP address (core's
  flood service, which keeps the IP address for that hour).

To add a check later, such as ALTCHA (self-hosted proof-of-work) or
Cloudflare Turnstile, add its widget in `ContactForm::buildForm()` and its
verification in `ContactForm::isSpam()`. Keep any key in a `drupalsettings:`
variable, not in config.

## Showing the form in a theme component

Canvas can't place blocks over MCP, so a component such as the contact band
can render the form itself. In the component's Twig template:

```twig
<section class="contact-band">
  <h2>{{ heading }}</h2>
  {{ av_contact_form() }}
</section>
```

The function returns the form's render array, with its JavaScript and cache
metadata, so the page stays cacheable. The thank-you and error messages are
shown in the theme's messages region.
