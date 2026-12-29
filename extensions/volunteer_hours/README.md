# Volunteer Hours

Keeps the time people give beside what they give. Log a shift from a person's profile, see their total there, and see everyone's under Views & Reports.

It is a working extension, and also the example to read before you build one. It is as small as a complete extension can be, and each file says what it shows and why it is done that way.

## Read it in this order

| | File | What it shows |
| --- | --- | --- |
| 1 | `composer.json` | The package: its namespace, its provider, and the DonorOS it was built for |
| 2 | `src/VolunteerHoursExtension.php` | Everything the extension adds, in one place: a section and an action on a profile, a view, an AI tool, and sample records for a demo |
| 3 | `src/VolunteerHoursServiceProvider.php` | What is wired up while it is enabled |
| 4 | `database/migrations` | A table of its own, named `ext_volunteer_hours_*`, and how it points to a core record |
| 5 | `src/Models/Shift.php` | A record of its own |
| 6 | `src/Actions/LogShiftAction.php` | The shape of every write: check the rule, one transaction, one table |
| 7 | `src/Services/HoursService.php` | Where figures come from, so that every screen gives the same one |
| 8 | `src/Livewire/ProfileHours.php` | A section on a profile |
| 9 | `src/Filament/Pages/VolunteerHours.php` | A view under Views & Reports |
| 10 | `src/Listeners/KeepHoursThroughMerge.php` | Reacting to a domain event |
| 11 | `src/Mcp/ListVolunteerHoursTool.php` | A tool that an AI connection, and the assistant, can read with |
| 12 | `tests/GuardrailsTest.php` | The test that proves it writes to no table but its own |

## What it leaves out, on purpose

- **An ability of its own.** The core's `ViewConstituents` and `ManageConstituents` already draw the line it needs. `extensions/matching_gifts` declares one.
- **A settings page.** It has nothing to set. `php artisan make:extension` writes one, and `extensions/webhooks` has a full one.
- **Any change to a core record.** Hours are not gifts. `extensions/matching_gifts` records a gift through the core's own action.

## Turn it on

Add `volunteer_hours` to `DONOROS_ENABLED_EXTENSIONS`. It needs no other setting, and sends nothing anywhere.

## Check it

```sh
php artisan donoros:extension:check volunteer_hours
vendor/bin/pest extensions/volunteer_hours/tests
```
