# CAI Mahindra UDO project conventions

- Confirm the Git root is this workspace before edits. The parent and nearby Mahindra CRM checkout are read-only references. Only connect a Git remote supplied for the standalone UDO project.
- Follow the original 18-page UDO Development Requirements as the source of truth. Use the MVP plan and approved six-phase roadmap to sequence the work. Preserve the original context, modules, business rules, workflows, acceptance criteria and all mandatory and approved requirements. Apply the approved technology stack.
- This repo uses Laravel and Blade at the root, Flutter/Dart in mobile/, MySQL, versioned REST, and official Meta Cloud API when messaging is implemented. Prefer Laravel facilities to additional infrastructure and dependencies.
- Reference conventions were verified in the Anhet CRM and CAI LMM checkouts. Use Eloquent models, grouped controllers, Laravel routes and migrations, Form Requests for validation, and Blade layout inheritance with card, form, table, and alert patterns. Keep business rules shared by web and API.
- Use PascalCase PHP classes, snake_case database columns and JSON keys, named Laravel routes, and Dart lower_snake_case file names. Declare Eloquent relationships and casts. Run Pint and dart format after changes.
- Enforce role and record authorization on the server before executing a write. Keep privileged mutations and their audit records in one transaction. Keep raw credentials and full staff mobile numbers out of audit payloads.
- Use the dedicated cai_mahindra_udo_dev and cai_mahindra_udo_test schemas with separate accounts. Run PHP tests through composer test. Keep .env, .env.testing, vendor/, .local/, and Flutter build output out of Git.
- Leave unconfirmed production policies pending or configurable. Keep the local password mode confined to local/testing. Never seed passwords, client locations, threshold values, payout amounts, or credentials.

## Requirements traceability and phase gates

- Maintain [the canonical Requirement Traceability Matrix](docs/REQUIREMENTS_TRACEABILITY_MATRIX.md). Before starting a phase, check the assigned requirements against the original sections, tables, diagrams, fields, API contracts and acceptance criteria. Reconcile discrepancies explicitly and keep mandatory work within the agreed release.
- Keep a stable unique ID for each requirement with its original section and page, classification, assigned phase, implementation status, implementation paths, test cases and results, and pending dependencies or decisions. Keep suggested and client-approval-dependent work visible and require approval before enabling it. Record approved changes and their effect on relevant IDs.
- At the end of every phase, cross-check the delivered work against the original requirements and update the matrix. Verify all applicable acceptance criteria using positive, negative, integration and regression tests. Mark a requirement verified only when both implementation and verification evidence are recorded. Report missing, partial, incorrect, blocked, and unverified items with their IDs.
- Stop after each authorized phase and await explicit approval before proceeding. Before production release, audit every requirement across the entire project. Release requires 100% implementation and verification of all mandatory and approved requirements with zero unresolved mandatory items.

## Release workflow

- After verifying a code change, push the intended commit to `Anees-Crm` in `Divya-Anhet/Mahindra-CRM`. Deploy that pushed revision to the existing EC2 demo after backing up the affected application data and files. Verify the deployed revision and application health. Report the blocker if either step cannot be completed.

## UI/UX and branding

- Use the supplied CAI Mahindra website screenshot as the primary design reference and approved CAI Mahindra brand guidelines and assets wherever available. Keep a consistent automotive theme with red accents, white and light-grey backgrounds, charcoal text, clear typography, deliberate spacing and useful icons. Use approved logos and product imagery only. Record any fallback reference used.
- Apply the [shared design system](docs/UI_DESIGN_GUIDELINES.md) to Laravel admin, Flutter salesperson, authentication, public QR and referral forms, and every existing and future module. Follow Anhet's Blade and component conventions. Maintain reusable colours, typography, spacing, inputs, buttons, cards, tables, dialogs and status indicators without unnecessary frontend dependencies.
- Design clear navigation, hierarchy and accessible, responsive layouts. Provide loading, empty, success, error, validation and network-failure states. Verify keyboard access, visible focus, readable text, touch targets and reduced motion. Keep QR codes large, high-contrast and easy to scan. Present required dashboards, reports, charts and tables professionally using actual data.
- For every phase, preserve business logic, functionality, permissions and acceptance criteria. Improve presentation within the authorized scope. Verify responsive behaviour and interaction states, capture screenshots with synthetic data, review consistency, and record UI evidence before requesting phase approval.

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.2. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== laravel/v12 rules ===

# Laravel 12

- CRITICAL: ALWAYS use `search-docs` tool for version-specific Laravel documentation and updated code examples.
- This project uses the streamlined Laravel 11+ structure: register middleware, exceptions, and routing in `bootstrap/app.php` and service providers in `bootstrap/providers.php`. There is no `app/Http/Kernel.php` or `app/Console/Kernel.php`, and commands in `app/Console/Commands/` auto-register.

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.

- Laravel 12 allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
