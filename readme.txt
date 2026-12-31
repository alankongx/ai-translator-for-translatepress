=== AI Translator for TranslatePress ===
Contributors: alankongx
Tags: translatepress, translation, gemini, openai, multilingual
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.8.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Translation engine for TranslatePress using Google Gemini or any OpenAI-compatible API. Every translation is mapped by ID and validated before it is saved.

== Description ==

AI Translator adds an engine to TranslatePress → Automatic Translation. It sends page text to Google Gemini (native API) or to any OpenAI-compatible API (OpenAI, DeepSeek, Zhipu, OpenRouter, relays) and hands translations back to TranslatePress only after they pass validation.

The guiding rule: **a wrong translation is worse than none.** A string that cannot be translated correctly stays untranslated (TranslatePress keeps showing the original) and is retried on a later page view.

= How translations are kept on the right string =

* Every string gets an ID; the model must answer with the same IDs in JSON (structured output where the API supports it). Answers are matched by ID, never by position.
* An answer is judged as a whole first. If an entry is missing, two different strings received the same text, or many entries fail validation at once, the answer is treated as misaligned and nothing from it is saved; the strings are retried in smaller batches.
* Answers cut off by the output limit, unreadable JSON, duplicate or invented IDs are never used.

= Validation before saving =

* Length relative to the source (catches shortened or swapped text), missing sentences.
* Numbers, links, e-mail addresses, placeholders, HTML tags and shortcodes must survive unchanged.
* Protected terms (brand names), model and material codes (TR90, UV400), technical standards and size labels must stay as written.
* Untranslated text: identical English, English left inside the translation, headlines and questions left in English.
* Wrong script (e.g. Arabic letters in a Spanish translation).
* Optional checks that may change the meaning — added claims (guaranteed, certified, in stock …) and glossary rules — are retried once, then saved with a flag in a review list (or not saved, in strict mode).

= Built for real sites =

* Long texts are split at sentence or block boundaries and rejoined; one failed part means the whole text is retried.
* Language variants are named in full in the prompt (Spanish (Mexico), Portuguese (Brazil) …).
* Uses TranslatePress' own daily character limit: characters are reserved before sending, released when a request was never answered.
* Time budget per page view, parallel requests, per-string back-off after repeated failures, cache.
* A circuit breaker stops requests on invalid keys, billing problems, rate limits, repeated server errors or repeated bad answers, and resumes by itself.
* Human translations (TranslatePress status "manually translated") are never touched: the engine only receives strings TranslatePress has not translated yet.
* JSON-LD structured data is never sent.

= Backfill queue =

Without visitors, pages are never translated. The backfill queue (Settings → AI Translator → Pro tools → Backfill queue) visits the translated version of your pages in the background, one page at a time, so TranslatePress translates them before a visitor arrives.

* The queue only visits pages; TranslatePress translates them through its normal pipeline, so every check above applies and nothing is written to TranslatePress directly.
* The page list is built from published content (home page, pages, posts, products, categories) plus extra addresses; edited content is queued again automatically.
* Limits: pages per minute, a daily character limit of its own, and a reserve of the TranslatePress daily limit kept for visitors. The queue waits while the provider has a problem (invalid key, rate limit, repeated bad answers).
* An optional monthly spending limit in US dollars (home page, and in the setup steps before you start) holds for everything that costs money: visitors, the queue, repairs and the AI check. Once it is reached nothing new is translated until the next month or until you raise it; finished translations stay.
* Page caches are bypassed for these visits, and a visit answered by a cache is detected instead of being counted as done.
* Internal visits are signed (HMAC, valid 5 minutes, single use). A forged or replayed signature is treated as an ordinary page view.
* Runs through WP-Cron, from the open admin page, or with WP-CLI: `wp aitp queue sync|start|pause|status|run|retry|clear`.

= Check and repair old translations =

Translations saved earlier by another engine may be misaligned, left in English or cut short. Settings → AI Translator → Pro tools → Audit & repair finds and repairs them. The home page does the same in two clicks ("Fix old translations": check, then "Fix them all").

* Repair by rule, without the AI and at no cost (0.7.0): a number cut off at the start of a translation ("4. Official…" saved without its "4.", "0.4 mm" as "4 mm") is put back, and a full stop added after the translation's own (Japanese "…です。.") goes. Older engines left both behind. "Fix them all" does these first and says how many there are; they are backed up and rolled back like any repair. Where it is not sure, it leaves the row for the AI or a person: a translation that numbers its own way ("Premièrement,", "一、"), a source language that writes "first" as "1." (German "1. Platz"). WP-CLI: `wp aitp audit quick-fix` (counts only; `--yes` repairs).

* Check: scans every machine translation in the TranslatePress tables (page text and interface strings) with the same validation as new translations, plus a cross-row check for one translation saved on unrelated texts and for runs of misplaced rows. No AI cost; runs in chunks through WP-Cron, from the admin page or with WP-CLI.
* Review: filter by language, problem and severity, compare original and translation side by side, select the rows to repair. A candidate list from another tool can be imported; a row counts only when its ID, original and old translation still match.
* Optional AI check (off by default): asks the model whether selected or suspicious pairs belong together. Counted against the daily character limit.
* Repair: the selected rows are backed up to the plugin's own table (downloadable per batch), then set back to untranslated — only if they are still machine translated with the same text as when checked, and only if they are on a known page (a page TranslatePress links the string to, or a mapped page that shows it). One such page per row is queued and translated again with full validation; rows on no known page are left as they are unless you tick "also reset rows on no known page", which queues every page of that language. Page caches of known cache plugins are purged; a CDN has to be purged by hand.
* Page map: TranslatePress links a string to a page only when it is inside the post content, so headings, menus and theme or page-builder text belong to no page. Mapping opens selected pages once in read-only mode (machine translation off, TranslatePress saves nothing for that request) and records which page-text rows each page shows, matched by the complete original text. Repairs and the auto repair use it to visit only those pages; selected pages can be downloaded as a candidate list for a page-by-page comparison.
* Test journal (for staging tests): while on, every translation this engine hands to TranslatePress is recorded with the exact state of the row before. "Undo translations of the test" puts rows that still hold exactly that translation back; rows TranslatePress added during the test are listed and downloadable, never deleted.
* Rollback per batch restores the backed-up text exactly; rows translated by hand in between are kept.
* Accepted list: translations people have already reviewed (for example rows fixed in an earlier clean-up) can be imported by ID, original and text. The check still lists them, but they are never counted as open and never repaired while their text is unchanged.
* Repair is refused, and the backfill queue waits, while TranslatePress uses another engine or automatic translation is off — otherwise another engine would translate the reset rows.
* Batch auto repair (off by default): works through the "Certainly wrong" findings of page text one batch at a time (20–500 rows, one language at a time). Each batch is backed up and reset, only the pages that show those strings are visited until they are translated again, the new translations are checked, and the next batch starts only if the batch came out clean. It stops by itself when more than 5% of a batch is still wrong or untranslated, when English is stored as a translation, on provider errors or failed page loads, when TranslatePress stops using this engine, or when a batch is rolled back. It has its own daily character cap (default: half the TranslatePress limit). "Probably misplaced" and "check meaning" findings, the accepted list, manual translations, structured data and interface text are never touched; rows still wrong afterwards are left for a person. Every batch can be rolled back.
* Human translations (status "manually translated") are never listed, changed or restored over. No table is emptied, no row deleted, at most 1000 rows per action.
* WP-CLI: `wp aitp audit scan|status|list|repair|quick-fix|rollback|import|ai-check|dismiss`, `wp aitp autofix status|settings|start|stop|run`, `wp aitp map start|run|stop|status|list|export|clear`, `wp aitp journal start|stop|status|undo|new-rows`. Commands that clear, roll back or undo ask first; without a terminal they need `--yes`.

= Let your own AI do it (0.8.0) =

People with a ChatGPT or Claude membership often have allowance left over. "Let my own AI translate" on the home page connects your own tool — Codex (in the ChatGPT desktop app, on the command line or in an editor) or Claude Code; any other tool that supports MCP servers over HTTP works too — and lets it repair wrong translations and translate what has none. It uses the membership's allowance, not an API key, and needs neither this engine nor a key: it also works while TranslatePress uses another engine.

* Press "Connect my AI", copy the settings into your tool, copy the sentence it is told. The tool then comes to the site for a pack of up to 30 texts at a time, translates them and hands them in, until nothing is left, a limit is reached or your allowance is used up. What is done stays; next time it goes on where it stopped.
* First what the check calls certainly wrong, then texts without a translation. What a rule can repair is repaired by rule, without the AI.
* Every translation goes through the same checks as those of the engine. What fails is sent back with the reason; after three tries the text is left for you. A pack whose answers belong to other texts is not used at all.
* It stops after the first 50 texts and shows ten of them before and after. It goes on when you press the button.
* Every text is backed up first. "Undo all of it" puts everything back byte for byte; what somebody changed or approved since is kept. All changes can be downloaded as a spreadsheet.
* The home page only shows this; the work happens in your tool. The plugin never sees your ChatGPT or Claude account.
* New articles are still translated by the engine TranslatePress uses. Without any engine they wait until your AI comes again.
* WP-CLI: `wp aitp agent status | connect --tool=codex|claude|other --user=<admin> | go-on | pause | limit <texts> | undo [--yes] | disconnect [<id>]`.

= Sitemap sync (optional) =

With Yoast SEO and TranslatePress SEO Pack active, Settings → AI Translator → Pro tools → Sitemap sync keeps the `<lastmod>` of translated addresses in step with translation fixes. Without those two plugins this part does nothing.

* Starts in observe mode: it only notes which translated addresses the sitemaps list and changes nothing. Sync mode has to be switched on by a person and can be switched off at any time; the sitemap is then exactly as before.
* A repair made in Audit & repair is recorded by itself once its new translation passed the check: one record per page and language whose own content changed, dated at the time of the check. Text shared by the whole site (menus, footer) is not recorded. Rolling a repair back takes its records back.
* Records can also be added by hand, imported from a CSV file (preview first) and undone per batch. An address that is not in the sitemap is refused with the reason.
* Only the date changes. No address is added or removed and hreflang links are untouched. URL (slug) translation stays with TranslatePress.
* It replaces the separate plugin "Alan Multilingual Sitemap Sync" and uses the same tables, so its records and mode are taken over as they are. While that plugin is active it stays in charge and this part only shows a note. Its WP-CLI commands (`wp amss …`) and the function `amss_record_verified_changes()` keep working.
* WP-CLI: `wp aitp sitemap status | read | import <file> [--apply] | undo <batch> [--yes] | mode observe|sync | feed <repair batch>`.

= Security =

* The API key is stored encrypted (libsodium or AES-256-GCM, key derived from the site's secret keys) and is never shown again, put in a URL, logged or sent to the browser. It can also be set in wp-config.php with `define( 'AITP_API_KEY', '…' );`.
* Requests are made from the server with TLS verification and without following redirects. Custom API addresses must use HTTPS.
* All admin actions require the `manage_options` capability and a nonce.
* There is one address for your own AI tool (`/wp-json/aitp/v1/mcp`), and only while a tool is connected; otherwise it answers 404. It asks for a key made for this one purpose: stored as a hash, shown once, valid until it has not been used for 90 days, the person who made it may no longer manage the site, or you disconnect it. With it a tool can fetch texts to translate and hand translations in, nothing else. It can be switched off under Pro tools → All settings.

= Requirements =

* TranslatePress (free or paid) with automatic translation available.
* An API key for Google Gemini or an OpenAI-compatible service — or your own Codex or Claude Code, if you only want existing texts repaired and translated.

== Installation ==

1. Upload the zip under Plugins → Add New → Upload Plugin and activate it.
2. Open Settings → AI Translator. The home page takes you through three steps on one page:
   1. Connect the AI service: choose the service, paste the key, press "Save and test" (one sentence is translated into every language).
   2. Start using it: a pre-launch check runs first (it only looks; about a minute). TranslatePress' settings are saved before the switch, and "Switch back to the old translation service" is always at the foot of the page.
   3. Done: optionally translate the whole site now.
3. Brand names, model numbers and fixed wordings: enter them under Pro tools → All settings (Protected terms, Glossary) before the first translations are made — best before step 2 of the home page, or right after it.

The manual way still works: Pro tools → All settings, then TranslatePress → Settings → Automatic Translation → "AI Translator (Gemini / OpenAI-compatible)".

= Switching from another engine (for example HHG for TranslatePress) =

Sites that used another AI engine often have pages that were never translated and some wrong translations. Recommended order:

1. Make a full backup (at least the database).
2. Install AI Translator and do step 1 of its home page (connect the AI service; every language is tested).
3. Enter your protected terms and glossary (Pro tools → All settings), then do step 2 of the home page ("Start using it"): it switches TranslatePress to this engine. By hand: TranslatePress → Automatic Translation → "AI Translator (Gemini / OpenAI-compatible)".
4. Do not deactivate the other engine plugin right away: the pre-launch check lists what it still does besides translating (for example right-to-left for Arabic, or extra page code). Deactivate it once those are covered and the site has run well for a while, and do not delete it yet, so you can switch back quickly. Until the engine is switched, the backfill queue does not run and repair is refused; the plugin list and the dashboard point to the home page.
5. Settings → AI Translator → Pro tools → Backfill queue → "Build page list and start" to translate pages nobody has visited yet.
6. Settings → AI Translator → Pro tools → Audit & repair → "Start check". The check is read-only and costs nothing.
7. If you have translations people already reviewed, add them to the accepted list first; they are never repaired.
8. Map the pages you care about (Page map & test journal), so repairs know which pages show which strings. Then repair a small batch first (one language, "Certainly wrong" findings, a few dozen rows), let the queue translate them again, check the pages, then continue in batches of at most 1000. Purge your CDN yourself.
9. If a batch looks wrong, roll it back under "Repairs"; the old text is restored exactly. "Only what did not come out well" puts back just the rows that are still untranslated or fail the checks.

== Frequently Asked Questions ==

= Why are some strings still in English? =

They failed validation or were not reached within the page view's time budget. They are retried on later page views. Settings → AI Translator → Pro tools → Status & log shows the reasons.

= Does it replace existing translations? =

Not by itself. The engine only translates strings TranslatePress sends to it, which are strings without a translation. Old machine translations change only when you ask for it: "Fix them all" on the home page, or under Audit & repair with "Reset selected (backup first)" or "Reset all certainly wrong matching"; they are backed up first and can be rolled back. Manual translations are never sent or changed.

= Can I use my ChatGPT or Claude membership instead of an API key? =

Yes, for what is already on the site: "Let my own AI translate" on the home page. The tool works while you let it run on your computer. New articles are not translated the moment a visitor opens them unless an engine is set up as well.

= Updates =

Updates come from the GitHub releases of this plugin. To turn update checks off: `add_filter( 'aitp_github_updates', '__return_false' );`

== Changelog ==

= 0.8.7 =
* Fixed: while your AI went through all short texts, the website stopped the work every few hundred texts and said its database takes no new entries, although nothing was wrong with the database. Whenever the last few texts of one stretch and the first of the next went into the same pack, some texts were picked twice, and the website mistook that for a database that does not save. Each text is now picked once. Should a text be noted as handed out already, the pack simply goes out without it; the work stops only when the database really takes nothing.
* Nothing that was saved is affected. If your AI was stopped this way, update and tell it to go on.
* No change to the database tables. To go back, install 0.8.6.

= 0.8.6 =
* The text you send to your AI now says which model to work with: the newest GPT-Sol in ChatGPT or Codex, the newest Sonnet in Claude, thinking depth "high" in both. That translates well and uses less of your allowance than the largest models. If your AI is set to something else and cannot switch by itself, it tells you where to choose and goes on with the work. The same advice is shown next to the text.
* No change to the database tables. To go back, install 0.8.5.

= 0.8.5 =
* A text this site stored more than once: TranslatePress sometimes keeps the same text in two rows (two visitors opened a new page at the same moment) and shows one of them. Until now a repair could land in the row nobody sees. The check of old translations now marks such texts when their translations differ, your AI is shown both and settles it, and the other rows take the same translation by themselves, each with a backup. Where a person wrote one of them, that translation is used, without any AI.
* New: "Let my AI go through all short texts". When a heading, a button or a label has the translation of another text, no check can tell, because the lengths fit. Your AI can now go through every short text once: what is right stays as it is (and is noted on the accepted list), only what is wrong is translated again. It is off until you press the button; on a large site it takes hours and a good part of your allowance. You can stop it at any time.
* Nothing is "left for you" any more: you need not read the languages of your site. What your AI tried several times without a translation that passed the checks stays as it is, and "Let my AI try these again" hands it out once more. What is no work for an AI (very long texts, data meant for programs, code the site cannot store) is named as such and no longer counted as left, so the card no longer asks you to tell your AI to start again when there is nothing it could do.
* When your AI translates a text anew and comes to the very words the site already has, they count as right and are noted on the accepted list. Until now such a text was left for a person.
* The level "A person should look" of the check is now called "Not sure".
* No change to the database tables. After the update the check of old translations runs once more by itself. To go back, install 0.8.4.

= 0.8.4 =
* Connecting your own AI is now one step. "Connect my AI" makes a text; you copy it and send it to your AI (Codex in the ChatGPT app, Claude Code or a tool like them), and it connects by itself and starts translating. No settings file, no Terminal, no restart. The panel says by itself when your AI is here. The settings to enter by hand, as before, are under "I would rather enter the settings myself".
* A text that was made but never used stops working when you make a new one, so making it several times does not fill the list of connected tools.
* The card says how many of the wrong translations only lost a number or a mark and are repaired by rule, without the AI, so the number your AI really has to translate is plain to see.
* New: your own AI can also look at the translations the check is not sure about ("needs a person" and "for reference"). It is off until you press "Let my AI look at these too" on the card. Your AI gets the text together with the translation the site has: when that translation is right it stays as it is and is noted on the accepted list (under a name of its own, where you can take the whole list back); only when it is wrong is it translated again, with a backup as always.
* When a translation turns out to have belonged to another text, the short texts right beside it (headings, labels, buttons) are looked at as well, and so on from one to the next, so a whole run of slipped headings is found from one end. It stops where the translations are right.
* The check of old translations marks a word or two whose translation is a whole sentence as "for reference": until now such headings passed, because the length check began at 20 letters.
* No change to the database tables. To go back, install 0.8.3.

= 0.8.3 =
* A new look for the plugin's pages: cards with round corners and soft borders, one blue for buttons, links and the open tab, bigger numbers on the home page, and the settings and tables of the pro tools in cards. Only the look: every button, text and function is where it was. Checked at phone width and with the keyboard alone; all text has a contrast of at least 4.5 to 1.
* No change to the database tables. To go back, install 0.8.2.

= 0.8.2 =
* "Let my own AI translate" uses less of your AI's allowance. WordPress writes one sentence into a page in several ways ("Kids' frames" in the title, "Kids&#039; frames" in a meta tag, "Kids&#8217; frames" in a feed), and TranslatePress keeps each as a text of its own. A text the site already has a good translation of in another spelling now takes that translation (with a backup, and undone with the rest) instead of going to the AI; of several spellings without one, one goes to the AI and the others take its translation. On one real site this was 29% of the texts without a translation. The card says how many. Not during the first 50 texts.
* Dates written for programs (the pubDate of a feed, "Tue, 29 Dec 2026 07:00:00 +0000", and ISO 8601 dates) are no longer translated, by no engine and no AI: a feed reader cannot read "mar, 29 dic 2026 07:00:00 +0000". The check finds those that were translated before ("a date for feed readers was translated"), and the repair by rule puts the original back.
* The AI is told to keep the mark of a cut-off text (…) at the end of its translation. Without this, one excerpt in ten had it in the middle of the sentence.
* No change to the database tables. A check that was finished is done once more by itself after the update, in the background and without any AI, so that translated dates are found. To go back, install 0.8.1.

= 0.8.1 =
* "Let my own AI translate": page titles left behind by a Chinese title template of Yoast SEO that is no longer in use ("Kids eyewear归档 - Page 2 of 9") are no longer handed out and no longer counted. No page shows them any more; on one real site they were 10,000 of 38,000 texts without a translation. Titles of a template still in use, and any other text with Chinese or Japanese in it, are translated as before. Nothing is deleted.

= 0.8.0 =
* New: "Let my own AI translate" on the home page. Your own Codex or Claude Code (or another tool that supports MCP) repairs wrong translations and translates what has none, with the allowance of your membership instead of an API key. It works next to any engine, also without one. Every translation passes the same checks, is backed up first and can be undone; it stops after the first 50 texts for you to look at. `wp aitp agent` on the command line.
* Rollback: when two batches changed the same text, the backups themselves say which change came last, not the numbers of the batches. A rollback by time that takes several goes also puts back rows that had to wait for another batch.
* When the database of the website does not answer for a moment, or TranslatePress is switched off meanwhile, a rollback no longer counts a backup as used up, and a check no longer takes the rest of a table for repaired: both go on later from where they were. A language taken off the site can be rolled back, too.
* A few texts, or one table, that the database does not take no longer hold up the rest of a rollback or of a check. A table that is empty for a while (to be imported again) does not use up its backups. Texts deleted since a repair no longer keep the test journal from being undone.
* Sites with a persistent object cache (LiteSpeed, Redis): TranslatePress could not set its daily character count back to 0 there, so automatic translation stopped after some days, with any engine; this plugin does it. The queue gets the report of a page that writes it after its answer.
* The check: a web address ends where a sign of the sentence begins (an Arabic comma, a dash, an emoji), one with Chinese, Japanese, Korean or Thai text right behind it ends where the address ends, two addresses joined by a sign ("www.a.com|www.b.com") are compared one by one, and tags TranslatePress stored in its own spelling (spaces in `style`, `&` as `&amp;`) are not called changed. After the update a finished check is repeated by itself in the background (read-only, free).

= 0.7.1 =
* The check no longer takes good Japanese and Arabic post titles for "source language left in translation" when the translation is stored inside the same escaped wrapper as the original (779 of 4,145 "certainly wrong" rows on one real site, all of them false alarms). Damage inside such a title is still found.
* A Greek letter standing alone is a symbol: "Delta E" written "ΔE", or "beta-titanium" written "βチタン", is accepted, both in the check and when a new translation arrives.
* After the update a finished check is repeated by itself in the background (read-only, free).

= 0.7.0 =
* New: a home page for people who are not technical. Three steps on one page to start (connect the AI service with a test per language, a pre-launch check, the switch), then three figures: translated today, spent this month (from a price list under Pro tools → Settings), pages in other languages not finished (count, finish now, pause). The seven tabs of 0.6 stay at their addresses as "Pro tools".
* New: pre-launch check — TranslatePress, the AI service, server limits, internal access, scheduled tasks, right-to-left languages, WordPress language files, what the old translation plugin still does to pages. Optional right-to-left fix for themes that do not set the direction.
* New: "Switch back to the old translation service": TranslatePress' settings are saved before the switch (last three) and written back in one go. Deactivating this plugin pauses automatic translation if this engine was selected; activating it again resumes it.
* New: "Fix old translations" card — check (read-only), then "Fix them all": a trial batch first, then batches of 200 until done; it stops by itself when more than 5% of a batch is still wrong; undone as one; a spreadsheet of what the AI could not fix; behind a CDN, the addresses to purge.
* New: repairs by rule, without the AI and at no cost — a number cut off at the start of a translation is put back, a full stop added after the translation's own goes (both left behind by older engines; 16,768 and 25,000 rows on one real site). "Fix them all" does them first; `wp aitp audit quick-fix` from the command line. Backed up, rolled back and undone like every repair.
* The check counts as certainly wrong: a translation several times too long (it belongs to other text), Chinese stored as Japanese, page data or the stand-in for "%" stored as text ("8%" as "81%"), and a product code changed inside a sentence. It no longer flags "ASTM F803-rated", "100MB" written "100 MB", ordinary wording such as "make sure", "medical-grade" or "on hand" as an added claim, or a code with one word left as it is. After the update a finished check is repeated by itself in the background (read-only).
* Chinese, Japanese and Korean sources: "1亿" and "100 million" are the same number.
* An error inside an answer with status 200 (relays) is read for what it is: a wrong key or an empty account pauses the engine instead of being retried as a server error.
* A long text keeps its translated parts when the provider limits the rate, times out or is paused; only the missing parts are sent again.
* Requests sent side by side respect WP_HTTP_BLOCK_EXTERNAL and the filter pre_http_request, like all other requests.
* A visitor's page: a later wave of requests is not sent when the time left cannot bring an answer (it would be paid for and cut off).
* All settings: choosing another AI service removes the API address of the previous one (the new key is not sent there); the connection test is disabled while changes are not saved.
* Pro tools: languages are shown by name with their code; the repair list has "Only what did not come out well" and "Show 100 more".
* New: "Sitemap" card with one switch (only with Yoast SEO and the SEO Pack).
* Answers of the admin's AJAX requests are in the admin's own language (TranslatePress switched them to the site language).
* Updates from GitHub keep the plugin's folder name, so a site that installed it under another folder name (for example from "Download ZIP") stays active after the update.
* Uninstall also removes the page list task and the home page's options.
* The admin notice that told people to switch the engine by hand and deactivate HHG is gone: until this plugin is in use, the plugin list and the dashboard point to its home page instead (the old plugin may still do things the site needs, such as right-to-left for Arabic; the pre-launch check says what). Found on the hosted test site.
* Language names follow the language the page is shown in (also from WP-CLI after switch_to_locale, where TranslatePress keeps get_locale() at the site language); dates are written the reader's way; the scheduler line of the pre-launch check gives the next run; "Save and test" says what it costs.
* Step 1 has a "Model" drop-down for each AI service: the recommended model, a cheaper and a more accurate one with their price against it, or any other model typed in. Recommended models and prices updated to December 2026.
* New: monthly spending limit (US dollars, off by default). Visitors, the queue, repairs and the AI check stop sending when it is reached and go on next month or when it is raised; a repair cut short puts the rows it could not translate back, and so do resets made by hand; a reset that would not fit is refused. Requests that got no answer in time count as an estimate. Costs are recorded at the price of the day, and shown per language.
* New: the log can be filtered (topic, level, language), paged and downloaded as CSV without keys; times are in the site's time zone.
* The check no longer takes good translations for wrong ones: post titles (TranslatePress keeps their original with escaped tags), loan words written the German way ("SKU-Management"), Chinese or Japanese words quoted in the original, bare tags. A changed product code ("OK-NEW08" stored as "OK-NUEVO08") is now certainly wrong and gets fixed. Sites checked before are checked again in the background after the update (read-only, free). Each text is also looked at once more with the current rules just before it is repaired, so nothing good is thrown away or paid for again.
* Cut-off tags, bare tags and texts that are only a product code are no longer sent to the AI.
* A visitor's first view of a page: the page text no longer waits until every text of the structured data has been translated one by one.
* "Fix them all" is faster: when only a few texts of a batch are still open, only their pages are opened again, not all pages of the batch.
* "Fix them all" finds more: wrong texts that were on no known page, mostly product titles, are looked for on the page of their own post (read-only visits, free) and then fixed there. What is still on no page is counted on the card.
* While a visitor is waiting, a request to the AI is only as long as the model can answer in time; long ones were cut off, paid for and lost.
* The cost shown before "Fix them all" includes the instructions sent with every request; the list of what could not be fixed says why.
* New commands: `wp aitp status`, `test`, `doctor`, `switch`, `switch-back`. Commands that clear, roll back or undo need `--yes` when there is no terminal to ask; a mistyped action is an error.
* Breeze, the Cloudflare plugin, Kinsta and WP Engine, which can only clear their cache as a whole, are cleared once translating has paused for 10 minutes (at the latest after 2 hours). Cloudflare only when its plugin's automatic cache management or APO is on; otherwise it is listed as "clear by hand".
* The review list links to the page and to the TranslatePress editor; languages are shown by name; every field has a label; all tabs fit on a phone.
* Admin scripts are printed inside the page: some themes strip the version from file addresses, so browsers kept an old script.
* Servers without curl's parallel mode send one request after the other and look at the clock before each.
* "Fix them all": a pause counts what was already changed; after a stop for too many failures you can look at the list and go on.
* New: Sitemap sync. The separate plugin "Alan Multilingual Sitemap Sync" 1.1.0 is now part of this plugin (same tables, same output), and repairs that passed their check are recorded by themselves. Off unless Yoast SEO and TranslatePress SEO Pack are active; observe mode by default. Going back to the stand-alone plugin: switch this part off first; the stand-alone plugin starts in observe mode again when activated.
* Requires TranslatePress 3.3.5 or newer; older versions get an admin notice and the engine is not offered.
* One text that the provider's content review refuses (HTTP 400 "Content Exists Risk" and similar) no longer pauses the engine: failed batches are split in halves until the one text is isolated; the rest of the batch is translated. The same applies to timeouts, safety blocks, truncated or unreadable answers.
* Two different texts that get the same translation ("Contact" / "Contact us") no longer make the whole answer look misaligned: only those texts are asked again on their own.
* Unusable answers for one language pause that language only; the provider is paused only when three languages are paused at once.
* Rate limits are no longer mistaken for billing problems (Gemini's per-minute 429 mentions "billing"); daily quotas and HTTP-date Retry-After are recognised.
* Thinking models behind OpenAI-compatible endpoints (DeepSeek reasoner, Qwen3, GLM, Kimi …) get output room for thinking; output limits stated in error messages are learned; reasoning blocks and text around the JSON answer are ignored. OpenAI reasoning models fall back from "minimal" to "low", never to the default effort.
* About 45 more languages, TranslatePress' three-letter codes, Simplified/Traditional, Japanese-without-kana and Korean-without-Hangul checks, non-English source languages, 万/千 units, Indian digit grouping and 12/24-hour times.
* PHP date formats and text direction strings are answered locally instead of being translated.
* TranslatePress' quote and punctuation rewrite of machine translations is switched off while this engine is selected.
* Status tab: languages currently paused and tokens used per day (last 7 days).
* Queue: a page is only "done" when TranslatePress had nothing left to send. Strings locked by another request no longer count as done; pages with progress are revisited after TranslatePress' lock (55 s) instead of at once.
* Queue: "Chosen pages" box — check which texts of a page are still untranslated (with the reason), or translate chosen pages first; they are checked again before being marked done. Also `wp aitp queue check|target|selftest`.
* Long texts split into segments keep finished segments, so the next attempt only sends what is missing.
* Visitors wait less: default time per page visit 10 s (was 25; a setting left at 25 is changed to 10 by the update — set it again if 25 was chosen on purpose); smaller batches when little time is left; a request cut off by the visit's own deadline is no longer counted against the provider.
* Large sites: the page list is built step by step in the background (200 posts per step); only published languages; WooCommerce cart/checkout/account pages skipped; extra pages of other sites are reported.
* Cache purging per URL for SiteGround, Cache Enabler, Nginx Helper, Varnish HTTP Purge, WP Fastest Cache, WP-Optimize and Hummingbird; both the raw and the normalised spelling of an address are purged.
* Locks that two requests cannot both take (also with Redis or Memcached); long work lists moved from options to a table.
* Smaller requests no longer multiply what a refused key or a rate limit costs: requests go out in waves, and after a wave the provider refuses for the whole account (key, billing, rate limit, missing model) the rest wait.
* Internal access self-test before the queue starts (redirects, HTTP authentication: `AITP_LOOPBACK_AUTH`); lost scheduled tasks are put back.
* Check results in three levels: certainly wrong, a person should look, for reference. "Reset all" and the auto repair only touch "certainly wrong"; the list shows that level by default. Possible misplacements need a dense run of wrong rows.
* Repairs reset every machine-translated row of the same original together (TranslatePress may keep several and show any of them); manual and accepted rows are kept.
* Repairs check first that this engine is selected, automatic translation is on, the provider is configured and not paused; otherwise nothing is reset.
* Text TranslatePress never translates (addresses, numbers) and stores as it is no longer shows up as "untranslated" and is not reset again and again.
* Plural interface strings are checked against the plural original.
* Auto repair: only rows the engine refused count as failures; rows the page visits did not reach are counted apart (more than half: it stops and asks for a look). Rounds go on while they make progress (at most 10 rounds or 30 minutes). Batches cut off before they were judged are taken on next time. When most wrong rows of a language are on no known page, a small sample of pages is read first. One batch per start by default; starting no longer resets anything in the form request. Pages deleted since they were read no longer stop it: it goes on with the next page and does not go there again.
* Rollbacks skip rows on the accepted list (also the test journal undo). New from the command line: `wp aitp audit rollback <batch> --only-bad` and `--since=<time>` (auto repair batches; `--all` adds batches started by hand); `wp aitp map start --sample`.
* "Translate just these pages" after a reset visits only the pages of that batch.
* A row shown on very many pages (menus, footers) is looked up on at most 20 pages; the whole page cache is cleared once instead.
* Repair batch records moved from an option (last 200) to a table; database version 8.
* Fixed (from the first part of 0.7.0): good Arabic translations were reported as mixed with another script on PCRE2 10.40 or newer.

= 0.6.6 =
* Fix: text that is already in the target language (TranslatePress keeps, for example, the language switcher labels of each language as originals) and comes back unchanged was rejected as "untranslated"; with two such strings in a batch the whole answer was thrown away as misaligned and after three such answers the engine paused for every language. Text with clear signs of the target language and no English function word is now asked about once and then kept and listed for review ("already in this language"). Entries handed back unchanged no longer make a batch look misaligned: they fail on their own and the rest of the batch is used. Only when half a batch or more comes back unchanged (strings already rejected for that before not counted) is the whole answer distrusted and counted against the provider. Real English left unchanged (titles, sentences, phrases with English function words) is still rejected and never saved.
* Fix: the same sentence stored twice by TranslatePress, once with "&" and once with "&amp;", received the same translation and the batch was thrown away as misaligned.
* Gemini 3.8 Flash and other models that refuse the MINIMAL thinking level: with thinking off the engine now sends a thinking budget of 0 instead of falling back to LOW (a batch of 40 strings used about 3,000 thinking tokens at LOW). LOW is used only when the budget is refused as well.
* DeepSeek: the preset model is deepseek-flash; with thinking off the engine switches DeepSeek's thinking off (about three times faster and cheaper) and uses JSON mode directly, as DeepSeek does not accept a JSON schema.

= 0.6.5 =
* Fix: "Undo" of the test journal after rolled-back repair batches emptied the rows those batches had put back (they went back to untranslated). Rollbacks now mark the journal entries they make obsolete, and batches rolled back by an earlier version are marked when the undo runs. The undo runs only when automatic translation is off and every repair batch of the test is rolled back, and goes on where it stopped when pressed again.
* Fix: rolling back an older batch before a newer one that reset the same rows wrote the older text over the newer batch's backup. Such rows are now skipped and the notice names the newer batches to roll back first.
* Fix: a rollback put the text back but left the row linked to a different original id in some cases; it is restored too.
* Repairs, rollbacks and the undo run one at a time (a lock left by a request that died is taken over after 15 minutes); a second one says what is running.
* Fix: the batch auto repair could start a second batch in the same request. New setting "Batches per start"; before each batch one mapped page is read without translating to check the signed internal visits work.
* Fix: TranslatePress' settings form dropped the keys of other translation engines that are switched off (for example HHG's key and model) whenever it was saved. They are kept.
* The page map takes addresses however they are typed (percent-encoded in upper or lower case, readable, with or without the trailing slash) and maps each page once.
* Page caches with LiteSpeed: WP-CLI commands leave changed pages to the background list instead of storing a growing purge header for the next visitor; WP-Cron run by WP-CLI (a server cron job) clears the LiteSpeed page cache once for the list; nothing is added to a response that already carries a LiteSpeed purge header; a purge stored in WP-Cron is sent right away.
* Notices for overdue WP-Cron tasks; the import and accepted-list notices count changed, untranslated, missing and unreadable rows apart. Uninstall also removes the lock, transients and cron hooks.

= 0.6.4 =
* Manual actions on findings (reset, "Not a problem", reopen, AI check, `wp aitp audit repair --yes`) take up to 1,000 rows at a time instead of 500. The batch auto repair keeps at most 500 rows per batch.
* Fix: admin pages answered with HTTP 500 after large repairs or rollbacks on LiteSpeed hosts. LiteSpeed Cache adds one tag per cleared page to a response header (about 41 bytes each), and in WP-Cron stores that header for the next request of any visitor; clearing hundreds or thousands of pages made headers of tens of kilobytes. Now one request clears at most 30 pages through LiteSpeed, and with LiteSpeed active more than 200 changed pages clear its page cache once as a whole (a header of a few bytes); other cache plugins still get the page list in the background.
* A repair or rollback form is carried out once: sending the same form again (reload after an error, back button, double click) does nothing and says so. The check page shows the last repair or rollback and whether it finished.

= 0.6.3 =
* Rollback counts in the repair list are read from the backup rows, so a rollback of a batch found from its backup rows, a rollback finished in several runs and a repeated rollback each count every row once (a record lost before showed twice its rows). Rows kept as they are stay counted apart. The notice after a rollback adds the total of the batch when earlier runs restored rows too.
* "Download backup" also lists the pages the batch queued and the "Only use these pages" list it was given.

= 0.6.2 =
* Repairs can no longer leave a batch without a record: the batch is recorded before the first row changes, and repairs and rollbacks keep running when the browser goes away. Batches whose record is missing or unfinished are found from their backup rows ("batch record incomplete") and can be downloaded and rolled back; a cut-off rollback finishes when run again.
* Page caches are cleared in the background, 50 addresses at a time, after the batch is recorded; LiteSpeed adds no admin notice per address; errors of cache plugins are logged and do not stop anything.
* Repairs visit pages from the page map first (pages only linked by TranslatePress are used for rows on no mapped page), and can be limited to a list of pages ("Only use these pages", `--pages=`).
* The check no longer calls a row untranslated when its original is already in the target language (it exists in no other language), for example language switcher labels.

= 0.6.1 =
* Fix: internal visits of pages with non-ASCII addresses (Japanese, Arabic, …) failed their signature check, because the HTTP library rewrites percent-encodings before sending. Both sides now sign the same normalised address (RFC 3986): page map and backfill queue work on such pages.
* A request that carries the internal-visit header but fails the check (format, expired, signature, replay) no longer becomes an ordinary page view: nothing is machine translated or saved, the page is not cached, and the reason is reported ("internal visit signature not accepted").

= 0.6.0 =
* Page map (new tab "Page map & test journal", `wp aitp map`): read-only visits record which page-text rows each page shows, including text outside the post content; candidate list per page for page-by-page comparisons.
* Repairs and the auto repair reset only rows on a known page and queue or visit only one such page per row; rows on no known page are left as they are unless you opt in (then every page of that language is queued, as before). A rollback no longer queues pages.
* Test journal (`wp aitp journal`): records what this engine translates during a test and undoes it exactly; rows TranslatePress added are listed, never deleted.

= 0.5.0 =
* Batch auto repair (off by default) on the Audit & repair page and `wp aitp autofix`: batch by batch, checked after each batch, stops by itself on failures; every batch can be rolled back.

= 0.4.0 =
* Accepted list for reviewed translations (admin page and `wp aitp audit protect|unprotect|protected`): listed by the check, never repaired.
* The backfill queue and repair stop while TranslatePress uses another engine (for example HHG) or automatic translation is off.
* Clearer notice when HHG is still the selected engine. Languages in imported lists are matched case-insensitively.

= 0.3.0 =
* Audit & repair: checks old machine translations (misaligned, English, cut short, broken structured data, lost placeholders), candidate list import, optional AI check, backed-up repair through the backfill queue, exact rollback per batch, WP-CLI commands.

= 0.2.0 =
* Backfill queue: translates pages nobody has visited yet, with speed and character limits, visitor reserve, pause on provider problems, page-cache bypass, signed internal visits, progress page and WP-CLI commands.

= 0.1.0 =
* First release: Gemini and OpenAI-compatible engines, ID-based mapping, whole-answer misalignment check, validation, long-text splitting, cache, back-off, circuit breaker, review list, status page, Simplified Chinese interface.
