# PaceQuill roadmap

## WordPress.org priorities for 12 December 2026

GitHub readme stable tag **1.0.5**. [Directory snapshot](https://wordpress.org/plugins/pacequill-post-scheduler/) **1.0.5**, 30+ active installations.

Help a publisher with a steady draft backlog answer why the next post did or did not go live. Keep daily limits, recycling and external cron visible together.

### Alternatives a user might consider

| Directory listing | Documented workflow | Active installs |
| --- | --- | --- |
| [Listing](https://wordpress.org/plugins/wp-scheduled-posts/) | SchedulePress combines an editorial calendar, missed schedule handling and social sharing. | 10,000+ |
| [Listing](https://wordpress.org/plugins/post-expirator/) | PublishPress Future schedules changes to existing content, including expiry. | 100,000+ |

These are published descriptions and rounded install bands observed on the review date. They do not measure search position or comparative performance.

### Next two decisions

1. **First release check** — Run 12 eligible drafts across a five-post daily limit with a five-minute server cron and traffic-triggered cron disabled. Cross local midnight and require the sixth post to resume in the next allowed window.
2. **Next milestone** — Repeat with overlapping workers, missed invocations, excluded categories and recycling enabled. Require no duplicates and reconcile published IDs with the activity log.

### Listing experiment

- **Proposed short description** — Publish queued WordPress posts at set intervals, recycle older posts and review skipped runs in the activity log.
- **First screenshot** — Show six eligible drafts, the fifth publication and the next due time. Explain a skipped check using the debug log.
- **FAQ to answer** — Why did publishing pause after five posts, and when should it resume?

Record the first 20 WordPress.org results for “WordPress auto publish drafts at intervals” in the same locale each week for eight weeks. Record absence as outside the first 20. Keep the slug fixed. Compare four weeks before and after the description change, log release dates and track the public install band. Treat 40+ active installs as a planning target, not a prediction. If visibility improves without a band change, observe five first-time users attempting the pictured task before adding features.

## Browser QA release gate (December 2026)

- Require Chrome DevTools browser checks on the existing WordPress/PHP matrix: settings save and persistence, enable/disable, permissions and invalid nonce, admin-only asset scoping, four widths (320/390/768/1440), local response timing and browser/PHP diagnostics.
- Preserve the existing GitHub release workflow's exact-commit CI dependency. A failed browser step blocks release; retain diagnostics for investigation and confirm a green rerun before merging. These tests are isolated fixtures, not production performance benchmarks or a complete accessibility audit.

- Initial browser results exposed a missing favicon on the disposable install and a deliberately unreachable embed in an existing cron fixture. Serve a valid icon and use a separate local post for the front-end check. WordPress 5.3.21's bundled jQuery admin scripts also trigger Chrome's retired unload permission diagnostic: record this exact core script/version/message in the report; all other console and network errors remain fatal. The plugin cannot repair a historical WordPress core script.
