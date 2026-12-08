=== Runevel ===
Contributors: psycho1985
Tags: seo, sitemap, structured data, redirects
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.4.100
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Review site pages and manage SEO metadata, structured data, sitemaps, redirects and navigation with explicit approval for changes.

== Description ==

Runevel Community provides site checks, page records, notes, history and local SEO tools. It supports metadata, indexing rules, XML sitemaps, structured data, redirects, navigation, media descriptions, language annotations and organization details.

Approve a Person record and associate it with the post in Organization settings. Add the [runevel_author] shortcode where the author card should appear. The card can include a job title, biography, areas of expertise, up to three educational institutions, awards and languages. Approved details also appear in Schema.org Person markup when Runevel controls schema output.

Add the Sitemap block or the [runevel_sitemap] shortcode to a page. For example, [runevel_sitemap post_types="page" taxonomies="none" sort="title"] lists pages by title. Separate type or taxonomy names with commas. Use * for all types or none to hide a group. The available sort values are default, title, published, modified and id. In Exclusions, enter comma-separated IDs for content and archive terms. For example, [runevel_sitemap exclude_posts="12,34" exclude_terms="7"].

The interface and bundled guide support Russian, US and UK English, German, French, Spanish for Spain and Mexico, Brazilian Portuguese, Simplified Chinese, Japanese, Korean and Hindi. Open Runevel in the WordPress administration area and use the setup wizard. You can set the target market separately from the interface language. This selection updates local business directory suggestions and the search engines available for manual site verification. Review proposed changes before confirming them. Search visibility, rankings and rich results are not guaranteed.

Community and Pro are separate packages. Community does not contain the Pro plan execution, analytics ingestion or AI generation implementation. Shared diagnostic screens may display records already stored on the same site. The Help section includes the full edition comparison.

Component licences and attribution are included in THIRD-PARTY-NOTICES.txt and LICENSE.txt.

= External connections and data =

HTTP requests expose the requested URL and its query parameters, the source IP address and ordinary request headers to the destination. By default, WordPress sets a User-Agent containing the WordPress version and site URL; requests that specify a Runevel User-Agent use that value instead. Resolving a destination can send its host name to the configured DNS resolver. Anonymous checks of this site can include a short-lived signed preview marker for the navigation or redirect being checked.

Local site checks do not require an external analytics or AI account. For a public URL check, the service operator is the owner of the destination website selected in that command. HTTP checks read explicitly selected public URLs, redirects, robots.txt and page response information. The destination receives the requested URL, ordinary HTTP request headers and the server IP address. Importing structured data from a URL or checking a language alternate can contact the selected destination when the corresponding command is submitted. These anonymous URL checks from the server do not send the WordPress login cookie or the complete database.

Output ownership, redirect and navigation previews also read public pages on the same WordPress site. Sitemap maintenance can verify a same-site public URL when eligible posts, terms or indexing settings change and when the background index is built. It uses a HEAD request and falls back to GET if the server does not support HEAD. Rendering the sitemap uses the stored index.

The content quality preview renders post content through WordPress and the installed theme and plugins. When existing saved content contains an embed, WordPress can contact that content's oEmbed provider if it needs fresh embed metadata. That provider receives the embedded URL, request headers and the server IP address. The preview suppresses oEmbed lookups and shortcode execution for unsaved changes. Provider policies are the policies published by the embedded site's operator.

The Organization editor checks the public URLs entered for an organization, including its website, logo, profile links and an enabled map. The destination receives the URL, ordinary HTTP request headers and the WordPress server IP address. When a card displays an external logo, the browser requests the configured image and its host receives the browser IP address and request headers, which can include a referrer. Use a local logo or remove the external image URL to avoid that request.

An organization location can embed Google Maps (Google) or OpenStreetMap (OpenStreetMap Foundation) after an administrator enables the external map for that location. When the map loads in the editor or on a displayed contact card, the browser sends the chosen embed URL and its parameters, its IP address and ordinary request headers to the map provider. The iframe sets a no-referrer policy. Clear the map permission and apply the change to stop loading the map. Google Maps terms: https://www.google.com/help/terms_maps/ and Google privacy policy: https://policies.google.com/privacy. OpenStreetMap Foundation terms: https://osmfoundation.org/wiki/Terms_of_Use and privacy policy: https://osmfoundation.org/wiki/Privacy_Policy.

External analytics, notification and AI connections cannot be configured in Community. Existing diagnostic records remain local. Community does not read saved AI credentials, contact a hosted AI account, create an AI account or generate AI content, including when a previous Pro connection remains in the database.

Runevel Store is the publisher's optional Pro purchase and account service on runevel.ru. The catalogue is requested only after an administrator submits the purchase form. The plugin requests public plans from https://runevel.ru/wp-json/runevel-store/v1/plans?mode=LIVE. A WordPress REST response indicating that this route does not exist triggers one request to the older https://runevel.ru/wp-json/navira-store/v1/plans?mode=LIVE route. The request exposes the server IP address and HTTP headers, including the Runevel plugin version in its user agent. It sends no WordPress login cookie or connection credentials. When purchasing is available and an administrator confirms the displayed quote, the browser opens [Runevel checkout](https://runevel.ru/checkout/?rv_lang=en_US) with the selected storefront language, plugin entry marker, selected plan, billing period, random purchase request identifier and published plan version. The [account-management link](https://runevel.ru/account/?rv_lang=en_US) also opens Runevel with the selected storefront language. Both browser navigations disclose the browser IP address and usual request headers to the store. Opening Community settings alone does not request the catalogue. Community works without the store or a paid account.

The optional hosted AI service belongs to the separate Pro workflow. No production AI service address is preset or offered by this Community package. Local Community tools work without that service or a paid account.

Browser visits and embedded resources can also include cookies for their destination when the browser permits them. The map iframe uses no-referrer; other destinations may receive a referrer under the browser's policy. The plugin's administration forms and AJAX requests send submitted fields to this WordPress installation using its authenticated session.

Schema.org and IANA vocabulary data are bundled locally; their source URLs are attribution references, not runtime download endpoints. The plugin does not download executable PHP, JavaScript or CSS from those sources.

= Service terms and privacy =

The Runevel Store [Terms of Service](https://runevel.ru/legal/terms/?rv_lang=en_US) and [Privacy Policy](https://runevel.ru/legal/privacy/?rv_lang=en_US) cover purchases and accounts. The store shows current purchase availability and directs visitors to sign in when checkout or account access requires it.

The Google Maps and OpenStreetMap Foundation terms and privacy links for the permitted map embeds are given above. For a URL check, imported URL, external organization logo or profile link, the destination is chosen by the administrator. Consult the terms and privacy policy published by that destination's operator before submitting the URL or permitting the browser resource. These operators are not covered by Runevel's policies.

== Installation ==

Windows-1251 and UTF-16 imports require mbstring or iconv. RSS previews and HTML analysis require DOM. Schema import from a URL requires cURL.

1. Back up the WordPress database and site files.
2. Upload the Community ZIP through Plugins > Add New > Upload Plugin, or copy the runevel directory to wp-content/plugins.
3. Activate Runevel and open its administration menu.
4. Complete the setup wizard, run a site check and review the bundled Help before applying changes.

== Frequently Asked Questions ==

= Source code and packaging =

The editable PHP, JavaScript and CSS sources are included in this plugin archive: the main plugin file, includes/, license/, assets/ and vendor/. JavaScript and CSS are supplied without a minification or transpilation step. Edit these source files directly; no npm, bundler, private repository or external build service is required to run the supplied code. Component licences and vendor provenance are in LICENSE.txt, THIRD-PARTY-NOTICES.txt and vendor/html5/source-manifest.json.

The gettext extraction template is languages/runevel.pot. Readable assets/copy.json and store copy JSON files are included, and includes/copy-gettext.php contains the literal gettext calls. Community does not ship a compiled MO catalogue.

To package modified source, create a ZIP containing the single runevel/ directory, with runevel/runevel.php directly inside it. Keep the supplied directory layout and the required files; do not add an extra parent directory. No compilation of PHP, JavaScript or CSS is needed before uploading that ZIP through the WordPress plugin installer.

= When requests run and how to stop them =

Activating Runevel enables maintenance of this site's sitemap data. Eligible post, term, metadata, media and site-setting changes can cause anonymous checks of this site's public URLs. Initial or restarted sitemap backfill runs in bounded WordPress background batches and can make the same checks. Reading an already materialized sitemap uses its stored rows. Changing which component publishes XML does not by itself disable these maintenance checks.

Other URL tools run when the authorized user submits their check, import or preview action. Schema import from a URL also requires its URL-approval control; file import reads the submitted file locally. Organization and language previews, approvals and application can recheck the selected public URLs before publication. Skip those actions to avoid their checks. Validating a selected destination can resolve its host name even if later input validation rejects the command.

Opening a page that displays a saved external logo or permitted map can load that resource in the browser. Remove the external logo URL or use a local image to stop its future external loads. Clear the map permission and apply the change to stop future map loads; a retained map URL is not checked or embedded while that permission is off. Reload or close an already open page to remove previously loaded external frames.

The Store catalogue can be fetched after the purchase form is submitted and a valid local quote is unavailable. Merely opening settings, including settings with an existing Pro licence, does not fetch the catalogue. Following the confirmed checkout or account link is a separate browser navigation. Avoid those purchase/account actions to keep using local tools without Store navigation.

To stop new Runevel execution on later WordPress requests, deactivate every active Runevel edition or copy in the relevant site or network Plugins screen. Another active copy can otherwise become the selected shared runtime. Deactivation preserves stored connection data; reactivation can resume configured account or background checks. It does not close an external account or cancel an external subscription. Already loaded browser resources are controlled by their open page and browser.

= Does Community require Pro or a paid account? =
No. Its local tools work without Pro or a paid service account. Pro is a separate installation for the capabilities listed in the edition comparison.

= Does activation publish changes or send the database to an AI provider? =
No. AI generation is absent from Community. Optional connections and explicitly selected URL checks have the data flows described above.

= What happens when I uninstall the plugin? =
Uninstallation preserves Runevel data. Data removal requires a separate confirmed command in the plugin interface. Keep a backup before deleting data. Migration preimages are written and verified in bounded chunks using native Sodium or the compatibility layer included in WordPress. OpenSSL is required to read older AES-GCM preimages. For large SQL recovery, the CLI stream supplies chunks to a private staging destination managed by the operator. Import the staged SQL only after the stream reports success. Migration preimages are encrypted and authenticated using keys derived from the WordPress authentication salts. Keep the WordPress configuration (wp-config.php), database and site files together for recovery; changing the authentication salts makes old encrypted preimages unreadable. These service preimages do not replace a complete site backup.

= Where is the documentation? =
Open Runevel > Help. The guide for each supported language is included in the plugin under docs/public/.

== Privacy ==

Runevel stores site configuration, selected page data, observations, change records and diagnostic history in the WordPress database. Redirect logging and retention depend on the configured site settings. Site backups can contain these records and saved encrypted connection credentials. Review enabled features and your own site's privacy obligations before collecting visitor request information or connecting an external service.

== Third-party data and licenses ==

Runevel is distributed under GPLv3; the full licence text is included in LICENSE.txt. Third-party attribution and applicable licence conditions are documented in THIRD-PARTY-NOTICES.txt.

The adapted Schema.org 30.1 vocabulary table is distributed under CC BY-SA 4.0, using the later-version option in section 4(b) of the original CC BY-SA 3.0 license. Original source: https://schema.org/version/30.1/schemaorg-current-https.jsonld. Attribution: Schema.org sponsors Google, Yahoo, Microsoft and Yandex. The original source remains under CC BY-SA 3.0: https://schema.org/docs/terms.html. Adaptation license: https://creativecommons.org/licenses/by-sa/4.0/. The table retains class/property names and relations while removing RDF prose and external vocabularies. Full attribution, source hash and warranty notice are included in THIRD-PARTY-NOTICES.txt.

The adapted IANA Language Subtag Registry data is covered by the CC0 1.0 dedication described at https://www.iana.org/help/licensing-terms. Source: https://www.iana.org/assignments/language-subtag-registry/language-subtag-registry. See THIRD-PARTY-NOTICES.txt for the bundled snapshot identity.

== Changelog ==

= 1.4.100 =
* Use less memory when opening the admin area and activity log.

= 1.4.23 =
* Publish a separate HTML sitemap at an unused site address from the sitemap settings.

= 1.4.17 =
* Find content and archives by URL slug when setting exclusions in the HTML sitemap block.

= 1.4.16 =
* Show publication dates next to content links in the HTML sitemap block or shortcode.

= 1.4.15 =
* Sort HTML sitemap links in either direction in the block or shortcode.

= 1.4.14 =
* Find content and archives by name while setting exclusions in the HTML sitemap block.

= 1.4.13 =
* Exclude individual content and archives from the HTML sitemap in the block or shortcode.

= 1.4.12 =
* Document the HTML sitemap and author card in the built-in guide in 12 languages.

= 1.4.11 =
* Filter the HTML sitemap by content type and taxonomy and sort links in the block or shortcode.

= 1.4.10 =
* Add educational institutions, awards and languages to approved author cards and Schema.org Person markup.

= 1.4.9 =
* Add a job title, biography and areas of expertise to approved author cards and Schema.org Person markup.

= 1.4.8 =
* Keep the selected storefront language when opening the Runevel account or checkout.
* Link to the English store terms and privacy policy from this readme.

= 1.4.7 =
* Redirect former dated post URLs to the current post-name permalinks.

= 1.4.6 =
* Choose a target market to see local business directory suggestions and verify the site with relevant search engines.

= 1.4.5 =
* Add Hindi to the interface and bundled guide.

= 1.4.1 =
* Use the site's language on a fresh installation. Preserve the language selected on existing installations.
* Localize dates and labels on the metadata screens. Improve the layout of translated screens.

= 1.4.0 =
* Add the interface and guide in eleven locales, including regional formatting and content checks for Chinese, Japanese and Korean.
* Keep local site analysis, notes, history and exports available without a paid service account.

= 1.2.4 =
* Renamed the bundled scripts and styles and aligned translation metadata with this edition.
* Runevel replaces the previous plugin of the same edition in the same activation scope while preserving site data.
* Updated directory review fixes, request handling and package compatibility.
