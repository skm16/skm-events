# SKM Events

## Testing

Test only what a change may have affected. Map each changed path to its tests with the table in README.md → Tests → "Which tests to run", and run those tests in one configuration (ACF absent, current WordPress).

Do not run the full suite, or the ACF Free/Pro and WordPress 6.5 + PHP 8.1 configurations, after every change. A full run is only for a release or a merge into `master`, or when a targeted test fails in a way that points beyond its area. Implementation plans list the targeted tests for each task, never "run the full suite".
