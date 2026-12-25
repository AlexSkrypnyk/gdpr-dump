# Threat model: GdprDump
<!-- threat-model-format: 1 -->

## System

GdprDump is a PHP command-line tool that dumps a MySQL database and anonymizes the data on the way out. It runs as `bin/gdpr-dump` from a Composer install or as the `gdpr-dump.phar` file attached to a release. An operator runs it by hand or on a schedule, with access to the source database (assumed). It has no network listener. The `tests/` and `docker/` directories, `compose.yaml` and `Makefile` are for development only.

## Principals

- P1 Database content author: anyone whose data is stored in the source database, such as a customer of the dumped application. Controls: column values. Trusted for: nothing.
- P2 Configuration author: the person who writes the YAML configuration or a shared template. Controls: table filters, SQL variable queries, conditions, converters and the output path. Trusted for: choosing what is dumped and how (assumed).
- P3 Operator: the person or job that runs the command. Controls: arguments, environment variables and database credentials. Trusted for: full control of the process.
- P4 Dump recipient: anyone who receives the dump file. Controls: nothing. Trusted for: anonymized data only.
- P5 Contributor: anyone who opens a pull request. Controls: the proposed code and workflow changes. Trusted for: nothing until merge.

## Assets

- A1 Personal data in the source database: a leak into the dump defeats the purpose of the tool.
- A2 Database credentials: they give direct access to the source database.
- A3 The source database: a dump must leave it unchanged.
- A4 The host that runs the tool: code execution there exposes A1 and A2.
- A5 The released phar: a modified file runs on every operator's host.

## Wanted

- W1 Personal data that a configured converter should replace reaches the dump unchanged (assumed). Where: S2, S3. Why: replacing it is the purpose of the tool.
- W2 A database value causes code execution or a harmful side effect during conversion (assumed). Where: S3. Why: P1 is the least trusted principal.
- W3 A configuration value bypasses the query or condition validators (assumed). Where: S2. Why: projects share templates.
- W4 Database credentials appear in the dump file (assumed). Where: S1, S4. Why: P4 receives the dump.
- W5 A pull request can alter or publish a release (assumed). Where: S5. Why: operators run the phar directly.

## Not wanted

## Validation

- V1 A finding names the principal, the input that principal controls and the code path from that input to the harmful operation (assumed).
- V2 `make test` runs the PHPUnit suite. The validator tests are in `tests/unit/Dumper/Config/Validation` and `tests/unit/Converter/ConditionBuilderTest.php`.

## Surfaces

### S1 Command line and configuration loading

- paths: `bin/**`, `src/AppKernel.php`, `src/Console/**`, `src/Config/**`, `app/config/**`
- reached by: P2, P3
- input: command arguments, YAML files and environment variables named in `%env()%` placeholders
- invariants:
  - I1 The compiled configuration is validated against the JSON schema before the dump starts. Enforced: `src/Console/Command/DumpCommand.php` `execute`.
  - I2 Environment placeholders accept only names that match `[A-Z][A-Z0-9_]*` and a fixed list of types. Enforced: `src/Config/Compiler/Processor/EnvVarProcessor.php` `parse`.
- sinks: file reads for configuration files, error output

### S2 Filters, SQL variables and conditions

- paths: `src/Dumper/Config/**`, `src/Dumper/Listener/TableFilterListener.php`, `src/Converter/ConditionBuilder.php`
- reached by: P2
- input: `where` expressions, variable queries, `skip_conversion_if` and converter conditions
- invariants:
  - I3 A `where` expression with a forbidden keyword or an unmatched closing bracket is rejected. Enforced: `src/Dumper/Config/Validation/WhereExprValidator.php` `validate`.
  - I4 A condition with a PHP variable, an assignment, a PHP tag or a static call is rejected before it reaches `eval`, and named function calls must match the allow list. Enforced: `src/Converter/ConditionBuilder.php` `validateToken`.
  - I5 An enabled converter on a column that is missing from the table stops the dump. Enforced: `src/Dumper/Config/ConfigProcessor.php` `validateTableColumns`.
- sinks: SQL queries on the source database, `eval`

### S3 Data conversion

- paths: `src/Converter/**`, `src/Dumper/Listener/DataConverterListener.php`, `src/Faker/**`
- reached by: P1, P2
- input: every column value of a table that has converters
- invariants:
  - I6 An exception in a converter stops the dump before the original value is written. Enforced: `src/Dumper/Listener/DataConverterListener.php` `getHook`.
- sinks: deserialization, regular expressions, dynamic Faker method calls

### S4 Database access and dump output

- paths: `src/Database/**`, `src/Dumper/MysqlDumper.php`
- reached by: P1, P2, P3
- input: connection parameters, dump settings and table metadata
- invariants:
  - I7 The dump session is set to read-only. Enforced: `src/Dumper/MysqlDumper.php` `getDumpSettings`.
  - I8 The DSN that verbose mode prints omits the user and the password. Enforced: `src/Database/Driver/MysqlDriver.php` `getDsn`.
- sinks: SQL queries, the dump file

### S5 Build and release

- paths: `.github/workflows/**`, `src/Phar/**`, `composer.json`
- reached by: P5
- input: pull request code and dependencies
- invariants:
  - I9 Only a tag push starts the release workflow. Enforced: `.github/workflows/release.yaml` `on.push.tags`.
- sinks: release assets

## Global invariants

- G1 PHP warnings and notices become exceptions. Enforced: `src/AppKernel.php` `initErrorHandler`.
