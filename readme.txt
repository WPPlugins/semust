=== SEMUST ===
Contributors: semust
Tags: seo, internal linking, content optimization, ai content, seo tools
Requires at least: 5.0
Tested up to: 7.1
Stable tag: 1.8.0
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

Yes. SEO titles, meta descriptions, Open Graph tags, image alt text, heading levels and post updates made by SEMUST are recorded on the page and can be undone from SEMUST. An undo only restores the old value while nobody has edited that field since, so your own edits always win.

= Can I reset my API key? =

Yes! If you believe your API key has been compromised or you simply want to generate a new one:

1. Go to your SEMUST account **Settings** > **Profile**
2. Click the **Reset** button next to your API key
3. Confirm the reset in the dialog that appears
4. Copy your new API key and update it in your WordPress plugin settings

**Important:** After resetting your API key, you must update the key in all WordPress sites using the SEMUST SEO Plugin. The old key will stop working immediately.

= Is my content safe? =

Yes! SEMUST only modifies your content when you explicitly approve changes in the SEMUST dashboard. No modifications are made without your consent.

= What features require this plugin? =

This plugin is required for any SEMUST feature that needs to read or modify your WordPress content, such as:

* Applying internal link suggestions
* Content synchronization
* Future integrations and features

For more details about SEMUST capabilities, visit [semust.com](https://semust.com).

= How do I get support? =

For support and questions, please visit [semust.com](https://semust.com) or contact us through the SEMUST dashboard.

== Changelog ==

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
