# Contributing

Thanks for helping improve URL Click Tracker.

## Reporting a bug

Open an issue with your PHP version, database version, web server, the steps that cause the problem, and any error message. Remove passwords, keys, and visitor data first.

## Security problems

Please do not post exploit details in a public issue. Use the private vulnerability report button on the repository's Security tab.

## Pull requests

- Keep each pull request to one change.
- Plain PHP, no framework and no build step.
- Use prepared statements for every database value and escape all output.
- Database changes go in a new numbered file in `tracker/migrations/`, for example `002_add_column.sql`.
- Test a fresh install before you submit.

Ideas that would help most: tested Nginx rules and automated tests.
