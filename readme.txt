=== PaceQuill Post Scheduler ===
Contributors: shahidirfan100
Tags: scheduling, posts, publish, recycle, scheduler
Requires at least: 5.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publish eligible posts and recycle older content at your chosen intervals, with publishing rules and a local activity log.

== Description ==

PaceQuill Post Scheduler publishes eligible posts automatically through WordPress scheduled tasks. Choose an interval, set publishing rules, and enable the scheduler. You can also recycle older published posts.

= Video walkthrough =

Set a publishing interval, test with one draft, and check the activity log.

https://www.youtube.com/watch?v=NnCgD0LI23M

* Fixed or random publishing intervals and a start delay.
* Post types, categories, authors, and keyword filters.
* Allowed hours for each weekday and excluded dates.
* Draft, pending, and published post eligibility, with optional random selection.
* Recycling rules, minimum post age, and matching calendar dates.
* Batch sizes, daily publishing limits, and restarting the interval after manual publication.
* A local activity log with a configurable entry limit and debug messages.

== Installation ==

1. Upload the `pacequill-post-scheduler` folder to `/wp-content/plugins/`, or install the ZIP through Plugins -> Add New.
2. Activate PaceQuill Post Scheduler.
3. Open Settings -> PaceQuill Post Scheduler, review the options, and enable scheduling when ready.

== Frequently Asked Questions ==

= How do I migrate from Auto Post Scheduler or Steady Post Scheduler? =

Back up your site and leave the old plugin installed while activating PaceQuill. It automatically imports settings and logs from Auto Post Scheduler, Steady Post Scheduler 1.0.0, and Steady Post Scheduler 1.0.1. No manual table renaming is needed.

Existing PaceQuill values are preserved. If both legacy settings formats exist, Steady's independent sps_* values take priority and missing values are filled from aps_*. Both log tables are merged. Exact entries already copied by Steady are imported once; different entries with overlapping IDs are retained with independent PaceQuill IDs. Execution locks and old migration flags are not copied.

Old site-level plugins are silently deactivated and both old scheduled tasks are removed. Enabled scheduling keeps its next check time where available; disabled scheduling remains disabled. If you manually deactivated an old plugin, it may already have saved a disabled status. Review the imported status before enabling scheduling.

After a successful import, the migration-complete notice appears once under Settings -> PaceQuill Post Scheduler. Review it before deleting the old plugins. Uninstalling old plugins after completion cannot remove PaceQuill's independent copied data. Source data is retained until you uninstall its old plugin.

A failed import pauses PaceQuill and retries on a later request. Do not re-enable an old scheduler during migration. On multisite, deactivate network-active predecessors through Network Admin first. Import runs separately when each site loads; activate PaceQuill per site and review each site's notice. Uninstall cleanup is scoped to the current site.

= Why has the scheduler not published anything? =

WP-Cron normally runs when visitors load your site. Low traffic can delay checks. Review the enabled status, next check, eligibility rules, weekday hours, excluded dates, and activity log. Your rules may exclude all available posts.

= Can I use a server cron job? =

Yes. Configure your host's scheduler to request your site's wp-cron.php regularly. Only disable WordPress's normal cron triggering after confirming that your server task works. PaceQuill continues to use the WordPress scheduled task API.

= Why does the dashboard report a missing scheduled task? =

PaceQuill attempts to restore a missing check when WordPress loads, including when a server cron job runs wp-cron.php. Scheduling must be enabled and migration complete. The status page warns if a queued check is at least five minutes overdue and shows how many posts PaceQuill published or recycled today. Review the activity log for checks skipped because of daily limits, date restrictions, or an unavailable scheduler lock. These details appear when Debug Mode is enabled.

= Will PaceQuill publish my imported drafts? =

Yes. Select the imported posts' type and enable Drafts under Eligible Post Statuses. Use Save and enable scheduling to apply your settings and start the scheduler. Check any category, author, keyword, or time restrictions if the imported drafts remain unpublished.

Posts scheduled in the WordPress editor follow their own WordPress publication date.

= How do eligibility and recycling interact? =

PaceQuill first selects posts matching your eligibility rules. If no eligible posts are found and recycling is enabled, it looks for published posts matching the recycling rules. Selecting published posts as eligible can make the separate recycling fallback unnecessary. Random selection changes the selection order.

= Will a cache clear when a post is published or recycled? =

PaceQuill uses WordPress post updates. Cache invalidation depends on your cache plugin or host. If an updated post is not visible, check that system's post-update behavior.

= Are existing custom filters supported? =

Historical aps_* filters remain as compatibility aliases and run before the corresponding pacequill_* filter. New integrations should use:

* `pacequill_eligible_query`: WP_Query arguments for eligible posts.
* `pacequill_recycle_query`: WP_Query arguments for recycling.
* `pacequill_update_post`: the post update when publishing an eligible post.
* `pacequill_recycle_post`: the post update when recycling a published post.
* `pacequill_get_users_args`: the author-selector user query.
* `pacequill_get_users_max`: the author-selector result limit.

Custom code directly accessing legacy functions, options, tables, or task names must be updated. PaceQuill uses the pacequill_ prefix, the site-prefixed pacequill_log table, and the pacequill_auto_post_hook task. Log IDs are internal identifiers and may change during import.

== Screenshots ==

1. The PaceQuill dashboard with scheduler status, publishing intervals, and post selection settings.
2. Post eligibility, recycling rules, publishing limits, and the activity log.
3. The same settings dashboard on a mobile viewport.

== Privacy ==

PaceQuill does not send scheduler data to external services or load remote fonts. Settings and logs are stored in your WordPress database. Logs can contain titles of published or recycled posts. Clearing the log removes its entries; uninstalling PaceQuill removes its current site's settings and log. Legacy data is left to the old plugin's uninstall routine.

== Credits ==

Derived from Auto Post Scheduler by johnh10. Rebranding and maintenance by Shahid Irfan. Distributed under the GNU General Public License, version 2 or later.

== Changelog ==

= 1.0.5 =
* Updated the declared WordPress compatibility to 7.2 after integration tests.
* Added a video walkthrough to the plugin description.

= 1.0.4 =
* Show overdue checks and daily usage separately on the settings page.
* Record cron starts and reasons for skipped checks in Debug Mode.
* Show the migration-complete notice once after importing from a previous scheduler.

= 1.0.3 =
* Restore missing PaceQuill checks during WordPress startup, including server cron, and preserve the next due time when updating.
* Save pending settings when enabling scheduling. Apply changed publishing intervals immediately and restart the interval on first publication of selected custom post types.
* Honor site-local weekday hours, excluded dates, and daily limits when a run publishes fewer posts than the batch size.
* Apply recycling age and anniversary rules in the site's timezone and avoid loading every published post into memory.

= 1.0.2 =
* Initial PaceQuill Post Scheduler release with a branded, responsive dashboard and new directory artwork.
* Preserves publishing controls and adds automatic import from both predecessor storage formats.
* Uses independent PaceQuill settings, logs, functions, and scheduled tasks.
* Uses WordPress.org language packs without bundled translations or manual text-domain loading.

== Upgrade Notice ==

= 1.0.2 =
Back up your site. Activate PaceQuill while the previous plugin is installed. Wait for migration completion and review the enabled status before deleting old plugins.
