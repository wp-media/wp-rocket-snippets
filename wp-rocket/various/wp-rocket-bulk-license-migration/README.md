# WP Rocket bulk license migration

Use these standalone scripts to rotate a WP Rocket license key and optionally change the account email across multiple WordPress sites on one server. The scripts use WP-CLI to identify sites using the old key, preview the migration, and save the validated credentials while preserving each site's WP Rocket settings.

## Setup

- Copy `rocket-bulk.sh` and `rocket-license-migrate.php` to the same private directory outside the web root. The server needs Bash, PHP CLI, WP-CLI, and `flock` for `apply`.
- In your private copy of the PHP file, set `old_key` and `new_key`. Set `new_email` if the account email is changing. Leave it blank to use each site's saved email.
- The wrapper scans `/home/*/public_html`. Set `ROCKET_SITE_ROOT` to change `/home` if your sites use the same layout under a different directory.

## Check

```bash
./rocket-bulk.sh check
./rocket-bulk.sh list
```

`check` generates `wp-rocket-installed.txt` and writes site URLs, eligibility, and WP Rocket versions to `latest-check/results.jsonl`. It makes no license changes.

Before applying, review the `eligible` sites and confirm they are on the intended WP Rocket version. `skipped_other_license` and `already_current` need no migration. Review `config_override` and `wp_rocket_unavailable` entries, and check `latest-check/errors.log` for sites WordPress could not load.

## Apply

```bash
./rocket-bulk.sh apply
```

Verify the check report and URLs shown, then type `apply` to confirm. The script rechecks each selected site and validates the replacement license online before saving. A rejected license leaves the saved settings in place.

Review `latest-apply/results.jsonl` for `changed`, then confirm those sites appear under the intended WP Rocket account. Previous reports stay archived. Settings backups are saved in the apply folder with `0600` permissions and listed in its report.
