# Version 7.2.0
* Display the job status as a colored badge (pending and queued, running, completed, completed with errors, crashed) in the lists, the dashboard and the job details. Add the `statusBadge` macro
* Highlight the number of errors in red in the history lists
* Scheduled dataflows list: replace the enable / disable icons by a toggle in the "Enabled?" column, and display the frequency in a human readable and translated form (e.g. `2 days 3 hours`)
* Rename "Estimated time" to "Average time" (it is the average of the past executions) and use the same "Number of successes" / "Number of errors" labels in the lists and in the job details
* Job log: display the lines in a scrollable monospace block, highlight the errors (red) and the warnings (orange), and always show a download button
* Fix the log download, which returned a 404 when the log was stored in the job exceptions instead of a stream, and which failed when the job label contained a `/` or a `\`. The log is now served as `text/plain`
* Job details: display the options in a monospace block that keeps the indentation
* Fix the `VERSION` constant

# Version 7.1.0
* Add one form field per dataflow option: a `DataflowType` implementing `OptionsFormTypeProviderInterface` provides a form type whose fields replace the YAML textarea in the job and scheduled dataflow popins. Options are validated with the dataflow's `OptionsResolver` (`DataflowOptionsFieldManager`)
* Add the `/options-fields/{mode}` route: the options fields are reloaded when the dataflow type changes in the popin
* Use Ibexa components (details, tabs, lists) for the dashboard, the tab lists and the job details page
* Restructure the job and scheduled dataflow popins (extra-large size): "General" and "Planning" sections on the left, the dataflow options in a panel on the right (one column below 992px)
* Hide the options panel when the dataflow type declares no option (checked through its `OptionsResolver`): the form then uses the whole width. Add `DataflowOptionsFieldManager::hasOptions()`
* Add MCP tools (requires Ibexa DXP 5.0.8+ and `ibexa/mcp`, optional): list dataflows, list executions, get an execution with a searchable log (plain text or regex, with context lines), and queue a dataflow execution after an explicit confirmation. See README

# Version 7.0.0
* [BC] Dates are now read and written in UTC, whatever the PHP default timezone is (requires a `code-rhapsodie/dataflow-bundle` version storing dates in UTC). Dates are displayed in the user timezone. See UPGRADE.md to convert the existing dates
* Fix the dates filled by the forms, which depended on both the PHP timezone and the user timezone
* Remove `UserTimezoneAwareDateTimeType` and `UserTimezoneAwareDateTimeTransformer`: the forms use the `DateTimePickerType` of Ibexa
* Add the `code-rhapsodie:ibexa-dataflow:convert-dates` command to convert to UTC the dates filled by the forms

# Version 6.7.0
* `NotModifiedProductFilter` now compares product attributes (per attribute type) and no longer skips the update of a product whose attributes changed or are unset, e.g. a null `checkbox` value
* Add `ProductAttributesComparatorInterface` (default `ApiProductAttributesComparator`, using the public product catalog API) and `ProductAttributeValueComparatorInterface` (tag `coderhapsodie.ibexa_dataflow.product_attribute_value_comparator`) to customize the comparison

# Version 6.6.0
* Add "Information" and "Log" tabs in the job popin, with content kept in memory, an empty log message and a back button to the executions history
* Add `?job=<id>` query parameter to open the job details popin directly (e.g. from an Ibexa notification)
* Improve form popins: focus the first field on open, reset fields and errors on close, disable submit while pending
* Fix scheduled dataflow form validation (constraints as PHP attributes)
* CI: test PHP 8.4 and 8.5 with lowest and highest dependencies, and add PHP CS Fixer, PHPStan (level 4, with banned code) and Rector checks
* Migrate tests to PHPUnit 12
* Apply PHP CS Fixer and Rector rules (PHP 8.4 syntax, non-Yoda comparisons)

# Version 6.5.1
* Fix missing permission check on scheduled dataflow edit (broken access control)
* Fix XSS in streamed job log output
* Require POST for enable/disable scheduled dataflow actions
* Fix 500 error (instead of 404) when a job or scheduled dataflow id does not exist

# Version 6.5.0
* Add `ibexa_seo` field comparator
* Add type filter
* Add count on dashbaord
* Add average time on scheduled tab
* Better options display

# Version 6.4.0
* Add the possibility to download the log file

# Version 6.3.0
* add stream exceptions management

# Version 6.2.0
* Added delete pending job button by

# Version 6.1.2
* Fix BillingAddressComparator

# Version 6.1.1
* Add missing status labels

# Version 6.1.0
* Add `ibexa_product_specification` comparator
* Add `attributes` in `ProductCreateStructure` and `ProductUpdateStructure`

# Version 6.0.1
* Fix taxonomy comparator

# Version 6.0.0
* Ibexa 5.0+ support
* Comparators for Ibexa Commerce / Experience field types

# Version 5.2.1
* Fixed datepicker in oneshot modal

# Version 5.2.0
* Added Dashboard tab

# Version 5.1.1
* Add branding label

# Version 5.1.0
* Added possibility to create one shot job from scheduled job

# Version 5.0.0

* Renamed bundle to IbexaDataflowBundle
* Replaced every trace of ezdataflow with ibexa_dataflow or ibexa-dataflow
* Added automatic replacement script

# Version 4.3.0

* Replaced date field with date picker

# Version 4.2.0

* Added error count columns to job tables
* Fixed scheduled job run history pagination

# Version 4.1.2

* Fix main menu label
* Fix redirection after adding a new oneshot job

# Version 4.1.1

* Fix NotModifiedContentFilter when creating new translation

# Version 4.1.0

* Allow Dataflow 4 by @jeremycr in https://github.com/code-rhapsodie/ezdataflow-bundle/pull/44

# Version 4.0.0

* Add compatibility with Ibexa 4.0+ and drop compatibility for eZPlatform 2 and Ibexa 3 
