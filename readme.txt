=== SEMUST ===
Contributors: semust
Tags: seo, internal linking, content optimization, ai content, seo tools
Requires at least: 5.0
Tested up to: 7.1
Stable tag: 1.9.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect your WordPress site to SEMUST - the all-in-one SEO platform for content optimization, internal linking, and more.

== Description ==

SEMUST SEO Plugin bridges your WordPress site with the [SEMUST SEO platform](https://semust.com), enabling seamless integration for all SEMUST features that interact with your content.

**What is SEMUST?**

SEMUST is a comprehensive SEO platform that helps you optimize your website with AI-powered tools including:

* **Internal Link Suggestions** - Automatically discover and apply internal linking opportunities
* **Content Optimization** - AI-assisted content creation and optimization
* **SEO Audits** - Comprehensive site analysis and recommendations
* **Keyword Research** - Find the best keywords for your content
* **And much more...**

Visit [semust.com](https://semust.com) to learn about all available features.

**Plugin Features:**

* One-click connect with your SEMUST account, or a copy-pasted API key
* Secure communication with timing-safe key validation
* Automatic content updates when you approve changes in SEMUST
* Every change SEMUST makes is recorded on the page and can be undone
* Compatible with popular caching plugins
* Lightweight and optimized for performance

== Installation ==

1. Upload the `semust` folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to Settings > SEMUST and click "Connect with my SEMUST account" (or enter your API key)
4. Start using SEMUST features with your WordPress site

== Frequently Asked Questions ==

= Where do I find my API key? =

With "Connect with my SEMUST account" you don't need one: log in, pick the project, and the site gets its own key.

To paste a key instead:

1. Log in to your SEMUST account at [app.semust.com](https://app.semust.com)
2. Open your project's **Settings** > **Integrations** > **WordPress**
3. Copy the key shown there

= Can I undo a change SEMUST made? =

Yes. Every change made by SEMUST is recorded on your own site and can be undone from SEMUST, or from Semust → Changes in wp-admin even when SEMUST can't be reached. An undo only restores the old value while nobody has edited that field since, so your own edits always win. Undoing an article takes it off the site and keeps it as a draft.

= Can I reset my API key? =

Yes! If you believe your API key has been compromised or you simply want to generate a new one:

1. Go to your SEMUST account **Settings** > **Profile**
2. Click the **Reset** button next to your API key
3. Confirm the reset in the dialog that appears
4. Copy your new API key and update it in your WordPress plugin settings

**Important:** After resetting your API key, you must update the key in all WordPress sites using the SEMUST SEO Plugin. The old key will stop working immediately.

= Is my content safe? =

Yes. Without SEMUST Sera, SEMUST changes your content only when you apply a change in the SEMUST dashboard.

SEMUST Sera is off until a site administrator turns it on in wp-admin. Under Semust → Permissions you decide, for every kind of change, whether Sera may do it by itself, only with approval, or never, and which pages, categories and dates are off limits. SEMUST can narrow these permissions but never go above them. Canonical addresses, noindex and redirects always need your explicit approval.

= What features require this plugin? =

This plugin is required for any SEMUST feature that needs to read or modify your WordPress content, such as:

* Applying internal link suggestions
* Publishing and updating articles from the SEMUST editor
* One-click fixes for titles, descriptions and headings
* SEMUST Sera, the assistant that works on your site within the permissions you give

For more details about SEMUST capabilities, visit [semust.com](https://semust.com).

= How do I get support? =

For support and questions, please visit [semust.com](https://semust.com) or contact us through the SEMUST dashboard.

== Changelog ==

= 1.9.0 =
* SEMUST Sera can propose a page's canonical address and take a forgotten noindex off a page. Both are closed until you open "Canonical, noindex, robots" under Semust → Permissions, and each one waits for your explicit approval. They are written into your SEO plugin's own fields and undo puts the old setting back exactly.
* Redirects: an address that is gone can lead to the page that replaced it (301). The rule goes where your site keeps its redirects (the Redirection plugin or Rank Math), otherwise Semust serves it, only on a 404. Closed until you open "Redirects".
* Structured data: missing Organization, WebSite, Article, BreadcrumbList, FAQPage and Product data is made from what WordPress already has and added to your SEO plugin's own graph. Nothing is added that the page doesn't show.
* Site settings: llms.txt, three safe security headers, XML-RPC pingback off, WordPress's own sitemap, the sitemap line and AI crawlers in the virtual robots.txt, and the IndexNow key file. Switching one off leaves nothing behind.
* Internal links: Sera can turn words a paragraph already has into a link to another page of your site, at most one a day per page.
* Articles: an article of Sera's content calendar goes on the site on its day, as your editor's own blocks, with its SEO title, description and focus keyword. Until then nothing is on your site, and nothing goes live without your approval unless you chose otherwise. Undo takes the article off the site and keeps it as a draft.
* Author profiles: a short biography and the profile addresses of the people who write on the site, only from what you told Sera. Each one waits for your approval. The organisation's social accounts can be added to Yoast SEO and Rank Math.
* Your own edits win: when you change something Sera wrote, Sera sees it and leaves that field to you.
* The SEMUST API key is stored only as a hash. If you go back to a version before 1.8.0, enter the key again.
* Fixed: llms.txt was sent with the status "404 Not Found", so most readers saw no file. Saving a post no longer leaves it empty until the next scheduled run.

= 1.8.5 =
* SEMUST Sera can add a short, direct answer right under one of your headings, or a section with a list or a few frequently asked questions, for searches where your page is close to Google's answer box. It answers only from the page's own content and the facts you confirmed, and every answer waits for your approval.
* Lists are written as your editor writes them (list blocks, or a plain list in the classic editor), and every addition is listed under Semust → Changes, where undo takes exactly those bytes out again.
* Answers follow the "Adding and refreshing content" permission group.
* Fixed (All in One SEO): undoing a change that had been the first SEO setting of a page removed the page's other All in One SEO settings as well. Undo now takes back only its own field.

= 1.8.4 =
* SEMUST Sera can add one section (a heading and its paragraphs) to a post or page for searches Google already shows it for but the content doesn't answer. It writes from the page's own facts and the facts you confirmed, and asks you instead of guessing. Every section waits for your approval.
* A section goes into the post's own kind of content (blocks or the classic editor), before the page's FAQ or closing heading or at the end, and is listed under Semust → Changes, where undo takes exactly those bytes out again. Pages built with a page builder (Elementor, WPBakery and similar) get no sections.
* Sections follow the "Adding and refreshing content" permission group.

= 1.8.3 =
* SEMUST Sera can fix links inside your pages' content: point links to redirected addresses straight at the final page, switch http links to https, remove nofollow from your own pages, give "click here" links a descriptive text, label links that have no text, and remove links to pages that no longer exist (the text stays). Links in menus, widgets and the theme are never touched.
* Every link change is listed under Semust → Changes and can be undone there, byte for byte. A link whose address is also kept in a block's settings is left for the block editor.
* Link fixes follow the "Link fixes" permission group.

= 1.8.2 =
* SEMUST Sera can read your SEO plugin's settings (Yoast SEO, Rank Math) and, only where you allow it, adjust them through the plugin's own settings: title templates, archive indexing, attachment pages, the XML sitemap, organisation name and logo, breadcrumbs and the default social image. Every change is listed under Semust → Changes and can be undone there.
* Focus keyword and cornerstone (pillar) content can be set for a page, so your SEO plugin's own analysis follows the page's main search query.
* A new permission group, "SEO plugin page fields". "SEO plugin settings" stays Off until you turn it on.
* Only the SEO plugin versions SEMUST has verified can be changed; any other version is read only.

= 1.8.1 =
* A top-level "Semust" menu replaces Settings → SEMUST (the old address redirects). With SEMUST Sera connected it holds Sera's overview (today, tomorrow, alerts, Stop), Waiting for approval (Approve, Reject, Postpone), Changes, Permissions and Notifications.
* Sera permissions: for every kind of change, Off, Allow or "Only with WordPress approval"; post types, categories, addresses, locked pages, freeze periods and the daily limit. SEMUST can narrow them but never go above them. Every change of a permission is kept in a history.
* Changes: every change SEMUST and Sera made on this site, with Undo per change and "Undo all of Sera's changes". It works when SEMUST is unreachable; fields edited since are skipped, never overwritten.
* In the editor: a "Semust Sera" panel to lock a page for Sera and undo its changes there. A "Sera today" Dashboard widget.
* The plugin still makes no outbound requests: SEMUST sends the panel's content to your site and reads your decisions from it.

= 1.8.0 =
* One-click connect: "Connect with my SEMUST account" opens SEMUST, you pick the project and the site gets its own key. No key to copy. Pasting a key still works.
* Every change SEMUST makes to an SEO title, meta description, Open Graph title, description or image, image alt text or heading level is recorded on the page and can be undone from SEMUST. Post updates sent from SEMUST are recorded and undoable too.
* Changes are checked before they are written: if the value on the site is no longer what SEMUST saw, nothing is written. An undo never overwrites an edit made after the change.
* SEO titles and descriptions are written where your SEO plugin reads them, including All in One SEO's own table. SEMUST can now see which SEO plugins are active and what the page really prints.
* Safer values: the Open Graph image must be on your own site, and text fields have length limits.
* WP Fastest Cache is now cleared after a change, alongside LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache and SiteGround.
* Sera mode (for the upcoming SEMUST Sera): off by default, with its own key and a switch only a site administrator can turn on. Nothing changes on your site until you turn it on.
* Fixed: since 1.5.1, titles sent for The SEO Framework were saved into its "remove site name" setting instead of the title.
* Fixed: post updates sent from SEMUST saved All in One SEO 4 titles and descriptions where All in One SEO does not read them.

= 1.7.2 =
* Fix: the API limit of 100 requests per minute now resets every minute. Before, it only reset after a full minute with no requests at all, so working through many internal link suggestions in a row could lock the connection with "Rate limit exceeded".

= 1.7.1 =
* Setup: the key is now found in SEMUST under your project's Settings → Integrations → WordPress. New SEMUST accounts get a key per project there; older accounts see their existing key in the same place.

= 1.7.0 =
* Internal link suggestions now work on Elementor pages (previously the link was written where Elementor does not read it).
* Only the link tags are added; the change is read back, rolled back on any mismatch, and can be undone from SEMUST.
* Fixed: llms.txt generation from the setup wizard failing with "Cannot set properties of null"; clearer message when a generation is already running.

= 1.6.0 =
* Fixed: the setup wizard never stored the API key. The settings sanitizer also ran for saves made outside a settings form and threw those values away, so neither "Verify" nor "Save & Continue" nor "Skip Setup" persisted anything. Verifying now saves the key immediately, and skipping saves whatever was typed.
* Fixed: saving the settings page with an empty API key field no longer erases the stored key. The field is no longer pre-filled with the secret, an empty value means "unchanged", and removing the key now needs an explicit checkbox.
* Fixed: saving the API Configuration form no longer resets every llms.txt setting and clears its scheduled regeneration. The two forms now use separate option groups, so saving one can never touch the other.
* The wizard no longer claims "Connection verified!" for what is only a format check. Test the real connection from your SEMUST dashboard.
* Added heading level fixer: locate a heading in page content and change only its level, from the Technical SEO audit.
* Only headings that live in page/article content are editable. Headings generated by the theme, comment form or Table of Contents widgets are reported as general structure and left alone.
* Byte-level safety checks, read-back verification and automatic rollback: the change is refused unless nothing but the heading level digit differs.
* /info now reports plugin capabilities so the dashboard can hide features this install cannot perform.
* Requires WordPress 6.0 for the heading fixer. Every other feature still works on WordPress 5.0.

= 1.5.1 =
* Fixed API key being cleared when saving llms.txt settings.
* Fixed the wizard generate button.
* Turkish translation for the auto-update text.
* Added SEOPress, The SEO Framework, Slim SEO and SmartCrawl support.

= 1.5.0 =
* Meta-only updates no longer wipe post content.
* Update response now returns the detected SEO plugin for clearer error handling.

= 1.4.2 =
* Fixed 403 permission denied on post updates via the API.

= 1.4.1 =
* Fixed empty llms.txt: added a database fallback when the homepage HTTP crawl fails.

= 1.4.0 =
* Added the llms.txt generator with an enable/disable toggle, database and sitemap URL discovery, SEO description extraction, batch processing with a progress bar, an auto-update schedule and a persistent generation log.

= 1.3.1 =
* Added featured image to post data, an authors endpoint and author selection on publish.

= 1.3.0 =
* Added fetch post by ID and support for draft, pending and private posts.

= 1.2.0 =
* Added media library management, featured image support and WordPress post management.

= 1.0.1 =
* Maintenance release.

= 1.0.0 =
* Initial release.
