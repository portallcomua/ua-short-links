# UA Short Links 2.0.0

WordPress plugin for site-root short URLs, a registered-user short-link cabinet, click statistics and advertiser placements.

## Admin short links

In WordPress admin open **Короткі посилання → Посилання**. Enter the destination URL and an available alias, for example:

- Destination: `https://hyperhost.ua/client/clientarea.php?action=productdetails&id=75294`
- Alias: `cpanel`
- Result: `https://your-site.example/cpanel/`

Aliases are unique across admin and public user links. Existing WordPress pages/posts and reserved WordPress paths cannot be used as aliases.

## Public user cabinet

The plugin creates the **Короткі посилання** page at `/shotlink/` with shortcode `[ua_short_links]`. Visitors can register directly on this page, sign in, create links and delete their own links. Each link displays its total click count.

## Advertisers and monetization

In **Короткі посилання → Рекламодавці**, manage advertiser contact details, destination URL, campaign text, placement dates, amount, payment date, payment type (cash, card or Freemius), Freemius checkout URL and campaign status. Advertiser records can be edited or deleted.

In **Короткі посилання → Монетизація**, configure the interstitial timer. A valid active campaign is shown before the short-link destination; the visitor can also open the advertiser's site in a separate tab. If no campaign is active, the interstitial still appears with an available-advertising notice.

## Updates and package

- Main branch: `main`
- Plugin slug: `ua-short-links`
- GitHub Release asset: `ua-short-links.zip`
- WordPress updater: `ua-repo-updater.php`
- GitHub Actions validates PHP, builds the installable ZIP and publishes the release.

Minimum requirements: WordPress 6.0+, PHP 7.4+.
