# PHP settings of a website

A PHP website uses FrankenPHP or Apache with PHP-FPM. This document tells you how to change the
php.ini values of a website, and how the panel and the agent check the values.

## Change the php.ini values

1. Open the website.
2. Select **Runtime**.
3. In the card **php.ini**, write one setting on each line, for example `memory_limit = 256M`.
   A line that starts with `;` is a comment. Do not put the value in quotes. The agent adds the
   quotes.
4. Select **Save php.ini**.

The panel starts a new container with the new values, and does a health check. If the health
check fails, the website continues with the old values.

To see the settings that you can change, open **Settings that you can change** below the
editor. The list gives the permitted values of each setting. Select **Add** to add a line with
an example value.

The CLI does the same. The values of `--ini` replace all the php.ini values of the website.
Thus, give each value that the website must keep:

```sh
cf runtime ini-settings
cf runtime set shop.example.com --ini memory_limit=512M --ini max_execution_time=120
```

The API is `PUT /api/v1/websites/{websiteId}/runtime` with `phpIni`, and
`GET /api/v1/php-ini-settings` for the list of settings. The object `phpIni` also replaces all
the values of the website.

## The settings

A website can change only the settings in the list. Each setting has one of these types:

| Type | Permitted values |
| --- | --- |
| `bool` | `On`, `Off`, `on`, `off`, `1` or `0`. |
| `enum` | One of the values of the setting, for example `E_ALL & ~E_DEPRECATED`. |
| `int` | A whole number in the range of the setting, with no `0` at the start. The unit can be seconds, megabytes or bytes. |
| `size` | A number of 1 to 6 digits with `K`, `M` or `G` at the end, or a number of bytes, in the range of the setting. |
| `timezone` | A time zone of PHP, for example `Europe/London`. |

The panel refuses `-1` (no limit), because a website must stay in its limits. It refuses a
number with `0` at the start, for example `0100`, because PHP reads it as an octal number. The
panel also
refuses the settings that can change the security of a website, for example
`disable_functions`, `open_basedir` and `auto_prepend_file`.

### The memory limit of the website

The values of `memory_limit` and `opcache.memory_consumption` cannot be more than the memory
limit of the website. The panel refuses a larger value.

A change of the plan or of the limits of the website can make the memory limit smaller than the
value. Then the panel sends a new php.ini file to the server, and the agent writes the memory
limit of the website in the file in place of the value. The panel continues to show the value
of the user. Thus the website starts with no error. When the memory limit becomes larger
again, the website gets its value again.

## How the panel and the agent check the values

The table `phpIni` in [`schema/input-rules.json`](../schema/input-rules.json) has the settings.
Each setting has its type, its range, a description and an example. The generator `cf-rules`
writes the table in the files of the two components:

- The panel API: `InputRules::PHP_INI`, which `App\Validation\PhpIni` uses.
- The agent: `phpIni` in `agent/internal/validate/rules_gen.go`, which `validate.PHPIni` uses.

The panel checks each value when a user saves it. The answer of the API has one error for each
value that is not valid, with the key `phpIni.KEY`. The editor shows each error next to the
number of its line.

The agent checks each value again before it writes the php.ini file. It refuses a key that is
not in the table. Thus a value that the panel did not check cannot change the php.ini file.

The panel does two more checks that the agent does not do:

- The value of a setting with `memoryBound` cannot be more than the memory limit of the
  website. The agent writes the memory limit in its place (refer to
  [The memory limit of the website](#the-memory-limit-of-the-website)).
- A time zone must be in the list of time zones of PHP. The agent checks only the form of the
  name.

### Add a setting

1. Add the setting to the table `phpIni` in `schema/input-rules.json`, in alphabetical order.
   Give the type, the description and an example. Give `min` and `max` for an `int` or a
   `size`.
2. Add valid and invalid examples to the section `phpIni` of `schema/input-vectors.json`, in
   alphabetical order. A setting with `memoryBound` also has examples in `overMemory`.
3. In the root directory of the repository, run the generator:

   ```sh
   (cd agent && go run ./cmd/cf-rules)
   ```

4. Make the web fixtures again, because the list of settings is in them:

   ```sh
   (cd api && APP_ENV=local php artisan demo:fixtures)
   ```

5. Run the tests of the components:

   ```sh
   (cd agent && go test ./internal/validate/ ./internal/rulesgen/ ./internal/quadlet/)
   (cd api && php artisan test --filter=PhpIni)
   (cd web && npx vitest run src/pages/website/phpIni.test.tsx)
   ```

Do not add a setting that can change a path, a program or a function that PHP loads, for
example `extension`, `auto_prepend_file` or `sendmail_path`.

A value of an `enum` with `"bare": true` is a PHP constant expression, for example
`E_ALL & ~E_DEPRECATED`. The php.ini file has such a value with no quotes, because PHP reads a
value in quotes as text. The generator accepts only PHP constants with `&`, `|` and `~` in such
a value.

A value of a different `enum` is in quotes in the php.ini file. The generator accepts only
words with letters, digits and the characters `_ . : / + -` in such a value. Thus a value
cannot have a quote, a backslash or `${`, which PHP reads as an environment variable.
