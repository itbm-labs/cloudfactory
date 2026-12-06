# Input rules

This directory has the input rules that the panel API (PHP) and the agent (Go) share.

| File                 | Contents                                                       |
| -------------------- | -------------------------------------------------------------- |
| `input-rules.json`   | The rules. This file is the only source of the rules.          |
| `dns-record-vectors.json` | Valid and invalid DNS records that one rule cannot check, for example the SvcParams of an HTTPS record. The tests of the two components run them. Refer to [docs/dns.md](../docs/dns.md#record-types). |
| `input-vectors.json` | Valid and invalid examples for each rule. The tests of the two components run them. |
| `pack-vectors.json`  | Valid and invalid changes to the example pack manifest. The tests of the two components run them. Refer to [docs/packs.md](../docs/packs.md#test-cases). |
| `stack.schema.json`  | The JSON Schema of the stack file. Editors use it. The panel checks the file with its own rules, and `StackSchemaTest` keeps the two the same. Refer to [docs/stacks.md](../docs/stacks.md). |

Do not change the generated files by hand. Refer to
[docs/development.md](../docs/development.md#input-rules) for the procedure to change a rule.

## Format of `input-rules.json`

### `rules`

Each rule has a name, for example `domain`, and these fields:

| Field       | Necessary | Meaning |
| ----------- | --------- | ------- |
| `what`      | Yes | The name of the value in an error of the agent, for example `the domain "x" is not valid`. |
| `doc`       | Yes | The comment in the generated code. |
| `message`   | Yes | The text that the panel shows to a user who typed a value that is not valid. |
| `pattern`   | Yes | A regular expression. It must start with `^` and end with `$`. |
| `also`      | No  | More regular expressions. The value must agree with each of them. |
| `not`       | No  | Regular expressions that the value must not agree with. |
| `maxLength` | No  | The largest length in bytes. |
| `empty`     | No  | `true` when an empty value is permitted. |
| `echo`      | No  | `false` when the error of the agent must not repeat the value, for example a long key. |
| `go`        | No  | The name of the Go function, if it is not the name of the rule with a capital letter. |

Use only the regular expression syntax of Go (RE2). PHP reads this syntax in the same way. The
generator refuses a pattern that Go cannot read, for example a lookahead. Use `also` and `not`
as an alternative to a lookahead.

`$` agrees only with the end of the value in the two languages. A value with a line feed at the
end is not valid.

### `fragments`

A fragment is a part of a pattern with a name. Write `{name}` in a pattern to use it.

### `sets` and `limits`

A set is a list of text values, for example the reserved database names. A limit is a number,
for example the largest number of arguments of a start command. The generator writes each set
and each limit as a constant in the two languages.

The constant of a limit starts with `Max` (Go) or `MAX_` (PHP). A limit with `"smallest": true`
is the smallest permitted number, and its constant starts with `Min` or `MIN_`.

### `phpIni`

The php.ini settings that a website can change, by their key, in alphabetical order. The panel
(`App\Validation\PhpIni`) and the agent (`validate.PHPIni`) check the values with this table.
Refer to [docs/php.md](../docs/php.md). Each setting has these fields:

| Field         | Necessary | Meaning |
| ------------- | --------- | ------- |
| `type`        | Yes | `bool`, `enum`, `int`, `size` or `timezone`. The rules `iniNumber`, `iniSize` and `timeZone` and the set `iniBooleans` give the form of the values. |
| `description` | Yes | The text that the panel shows for the setting. |
| `example`     | Yes | A valid value. The panel adds it with the setting. |
| `min`, `max`  | For `int` and `size` | The range: a number in the unit of an `int`, or bytes for a `size`. |
| `unit`        | No  | The unit of an `int`: `bytes`, `megabytes` or `seconds`. |
| `values`      | For `enum` | The permitted values. |
| `memoryBound` | No  | `true` when the value cannot be more than the memory limit of the website: a `size`, or an `int` in bytes or megabytes. |
| `bare`        | No  | `true` for an `enum` of PHP constant expressions. The php.ini file has the value with no quotes. |

## Format of `input-vectors.json`

Each rule has a list `valid` and a list `invalid`. An example is a string, or an object for a
long value:

```json
{ "repeat": ["ssh-rsa ", ["A", 8184]] }
```

A string in the list is used as it is. A pair repeats its string that number of times.

The section `phpIni` has examples for each php.ini setting, for a website with the memory limit
`memoryBytes`. Each setting has a list `valid` and a list `invalid`. A setting with
`memoryBound` also has a list `overMemory`: values in the range of the setting that are more
than the memory limit. The panel refuses them, and the agent writes the memory limit in their
place. The list `unknown` has keys that are not settings.

## Values that are not in this file

Some checks are not patterns. They stay in the code:

- The agent: `validate.PanelURL`, `validate.SftpPort`, `validate.Port` and
  `validate.TenantDatabaseName` (the name must start with the Unix user of the website).
- The panel: the rules for values that the panel does not send to the agent.
