# Upgrading to 5.0

This release replaces atoum with PHPUnit 13 as the project's test framework: downstream packages that ship their own test suites on top of Foundation's `Tester\*` helpers need the changes described in sections 1 to 6.

It also changes the library itself. Read the sections that match what your application does:

- `ConverterClient::toPgStandardFormat()` may return null (section 7).
- The integer, boolean and date converters follow PostgreSQL instead of silently altering values (section 8): applications writing untyped data (request or import values, test fixtures) to such columns should read it.
- `PgEnum` replaces `PgBackedEnum` and handles pure enums (section 9).
- The geometric converters write the given type and every digit, and refuse a malformed description (section 10).
- Values Pomm cannot send to an untyped parameter (`$*`, `$1`) are refused (section 11).
- Arrays and composite types are read and written as PostgreSQL does (section 12).
- `connection:persist` is applied as documented: the default no longer opens persistent connections (section 13).
- Mixed case type names are quoted in the SQL converters write (section 14).
- Some converters need an open connection to write a value (section 15).
- `Inspector::getTableFieldInformation()` declares that it never returns null (section 16).
- `ResultHandler::fieldExist()` looks up the exact field name (section 17).
- Since 5.1.0, `Inspector::getTypeEnumValues()` returns an empty array for an enum without label (section 18).
- Since 5.1.0, `Inspector::getPrimaryKey()` gives the key columns in the order the key declares them (section 19).
- Since 5.1.0, the `Inspector` reports type names that read back as the same type (section 20).
- Since 5.1.0, a result field is read with the converter registered for its type qualified by its schema (section 21).
- Since 5.1.0, a `$*::type` parameter is converted as PostgreSQL reads its type (section 22).

## 1. Update your test base classes

The atoum helpers are gone:

| Removed (4.x)                                      | Replacement (5.0)                                    |
| -------------------------------------------------- | ---------------------------------------------------- |
| `PommProject\Foundation\Tester\VanillaSessionAtoum` | `PommProject\Foundation\Tester\VanillaSessionTestCase` |
| `PommProject\Foundation\Tester\FoundationSessionAtoum` | `PommProject\Foundation\Tester\FoundationSessionTestCase` |

Both replacements extend `PHPUnit\Framework\TestCase`. The contract is otherwise identical: `buildSession(?string $stamp = null)` and the abstract `initializeSession(Session $session)` are preserved verbatim, so subclasses only need to update the `extends` clause and rewrite the test method bodies themselves.

```diff
-use PommProject\Foundation\Tester\FoundationSessionAtoum;
+use PommProject\Foundation\Tester\FoundationSessionTestCase;

-class MyConverterTest extends FoundationSessionAtoum
+class MyConverterTest extends FoundationSessionTestCase
 {
     protected function initializeSession(Session $session): void { /* … */ }
 }
```

## 2. Rewrite atoum assertions to PHPUnit

Foundation's own migration followed these rules; applying them verbatim to downstream tests is mechanical:

| atoum                                                    | PHPUnit                                                   |
| -------------------------------------------------------- | --------------------------------------------------------- |
| `$this->string($x)->isEqualTo('y')`                      | `self::assertSame('y', $x)`                               |
| `$this->integer($x)->isEqualTo(N)`                       | `self::assertSame(N, $x)`                                 |
| `$this->float($x)->isEqualTo(N)`                         | `self::assertSame(N, $x)`                                 |
| `$this->boolean($x)->isTrue()` / `isFalse()`             | `self::assertTrue($x)` / `assertFalse($x)`                |
| `$this->array($x)->isIdenticalTo([...])`                 | `self::assertSame([...], $x)`                             |
| `$this->array($x)->isEmpty()`                            | `self::assertEmpty($x)` or `assertSame([], $x)`           |
| `$this->array($x)->hasSize(N)` / `->size->isEqualTo(N)`  | `self::assertCount(N, $x)`                                |
| `$this->array($x)->hasKey('k')`                          | `self::assertArrayHasKey('k', $x)`                        |
| `$this->object($x)->isInstanceOf(Y::class)`              | `self::assertInstanceOf(Y::class, $x)`                    |
| `$this->object($x)->isIdenticalTo($y)`                   | `self::assertSame($y, $x)`                                |
| `$this->variable($x)->isNull()` / property `->isNull`    | `self::assertNull($x)`                                    |
| `$this->string($x)->contains('y')`                       | `self::assertStringContainsString('y', $x)`               |
| `$this->string($x)->length->isEqualTo(N)`                | `self::assertSame(N, strlen($x))`                         |
| `$this->newTestedInstance(...)`                          | Explicit `new TestedClass(...)`                           |

### Exceptions

A single atoum chain can assert many exceptions in one test method. PHPUnit's `$this->expectException(...)` only declares one exception per method, so chains with multiple `->exception(...)` blocks must be rewritten with `try { … } catch (…) { … }`:

```diff
-$this->exception(fn () => $obj->doA())
-    ->isInstanceOf(SomeException::class)
-    ->message->contains('boom')
-    ->exception(fn () => $obj->doB())
-    ->isInstanceOf(OtherException::class);
+try {
+    $obj->doA();
+    self::fail('Expected SomeException was not thrown.');
+} catch (SomeException $e) {
+    self::assertStringContainsString('boom', $e->getMessage());
+}
+
+try {
+    $obj->doB();
+    self::fail('Expected OtherException was not thrown.');
+} catch (OtherException $e) {
+}
```

### Mocks

| atoum                                                    | PHPUnit                                                   |
| -------------------------------------------------------- | --------------------------------------------------------- |
| `new Mock\Some\Interface()`                              | `self::createStub(Interface::class)`, or `$this->createMock(Interface::class)` when the test sets expectations (PHPUnit 13 gives a notice for a mock without any) |
| `$mock->getMockController()->m = 'value'`                | `$mock->method('m')->willReturn('value')`                 |
| `$this->calling($mock)->m = fn (): never => throw $e`    | `$mock->method('m')->willThrowException($e)`              |
| `$this->mock($mock)->call('m')->once()`                  | `$mock->expects(self::once())->method('m')` (declared *before* the action) |
| `$this->mock($mock)->call('m')->withArguments('x')->once()` | `$mock->expects(self::once())->method('m')->with('x')` |

Atoum generated `Mock\…` subclasses automatically. If you were mocking a concrete class with constructor arguments, use `getMockBuilder(Foo::class)->setConstructorArgs([…])->onlyMethods([…])->getMock()` when the test sets expectations; otherwise a real instance is often enough (Foundation's `ListenerPoolerTest` attaches an action to real `Listener` objects).

## 3. Narrative `assert` calls

atoum's `$this->assert("scenario")` lines are labels for reporting. Drop them, or convert them to one test method per scenario (`#[DataProvider]` also works if the scenarios share a single assertion body).

## 4. Forced new connections

The new `*TestCase` helpers set `connection:persist => false` in the session builder, whatever the test configuration says, so that each call to `buildSession()` opens its own connection. Atoum forked a process per test method; PHPUnit keeps the whole suite in a single process, so a persistent connection would be shared by the tests and keep the prepared statements of previous tests (`prepared statement "…" already exists`). If you build sessions by hand in tests, do not enable `connection:persist` (see section 13).

## 5. Composer script

`composer test` now invokes PHPUnit. The single-file / single-method runners change accordingly:

```diff
-php vendor/atoum/atoum/bin/atoum --no-code-coverage -f sources/tests/Unit/PommTest.php
+php vendor/bin/phpunit sources/tests/Unit/PommTest.php

-php vendor/atoum/atoum/bin/atoum --no-code-coverage -f sources/tests/Unit/PommTest.php -m testConstructor
+php vendor/bin/phpunit --filter testConstructor sources/tests/Unit/PommTest.php
```

## 6. Autoload-dev prefix

The PSR-4 prefix for the package's own tests changed from `PommProject\Foundation\Test\` to `PommProject\Foundation\Tests\` (the `sources/tests/` directory already used the plural name). This does not affect downstream packages — only contributors who patch Foundation's own test tree.

## 7. `ConverterClient::toPgStandardFormat()` may return null

Its return type is widened from `string` to `?string`, matching `ConverterInterface::toPgStandardFormat()`: it returns null when the wrapped converter has no standard format for the value — with Foundation's converters, for a null value (sent to PostgreSQL as SQL NULL). It used to fail with a `TypeError` in that case.

- Subclasses overriding it with a `string` return type remain valid (covariant return type): nothing to change.
- Code calling it directly and relying on a `string` should handle null; static analysers will now report it. None of the Pomm packages (ModelManager, Cli, bundle, Symfony bridge) call it: they use `getConverter()` and call the converter itself.

## 8. Integer, boolean and date values follow PostgreSQL

The integer (`int2`, `int4`, `int8`, `oid`), boolean and date (`date`, `time`, `timestamp`, `timestamptz`) converters used to turn any value into an integer, a boolean or a `DateTime` with PHP's rules, silently storing another value than the one given. They now follow PostgreSQL:

- strings are passed unchanged: PostgreSQL accepts or rejects them by its own input rules, raising a `SqlException`;
- other PHP values follow PostgreSQL's assignment rules, i.e. what PostgreSQL does when storing a value of that type into a column of the target type: a PHP float, which is a `double precision`, is rounded half to even into an integer, as `12.5::float8::int4` gives `12` (a `numeric` such as the SQL literal `12.5::int4` would give `13`); a boolean is not stored into an integer or a date column, a number into a boolean or a date column (`ConverterException`).

| Converter | Value | 4.x wrote | 5.0 |
|---|---|---|---|
| `PgInteger` | `''`, `'abc'` | `0` | rejected by PostgreSQL |
| | `'12.7'` | `12` | rejected by PostgreSQL |
| | `12.7`, `12.5`, `13.5` | `12`, `12`, `13` (truncated) | `13`, `12`, `14` (rounded half to even) |
| | `'99999999999999999999'`, `1e20` | a clamped value | rejected by PostgreSQL (out of range) |
| | `true`, `false` | `1`, `0` | `ConverterException` |
| `PgBoolean` | `'1'`, `'t'`, `'true'`, `'yes'`, `'on'` | `false` | `true` |
| | `''`, `'abc'` | `false` | rejected by PostgreSQL |
| | `1`, `0`, `2`, `1.0` | `false` | `ConverterException` |
| `PgTimestamp` | `''` | now | rejected by PostgreSQL |
| | `'2024-02-30'` | 2024-03-01 | rejected by PostgreSQL |
| | `'+1 day'`, `'12.7'`, `'t'` | tomorrow, today 12:07, now in another time zone | rejected by PostgreSQL |
| | `'26-11-25'` | 2026-11-25 | rejected by PostgreSQL (year-month-day needs four year digits) |
| | `false`, `20240101`, `1.5` | now, 2024-01-01, today 01:05 | `ConverterException` |

Unchanged: integers, integer strings (`'12'`, `' 7 '`, `'+3'`), integer backed enums; PHP booleans; `DateTimeInterface` objects and the date strings PostgreSQL reads (`'2024-01-02'`, `'2024-01-02 03:04:05+02:00'`, `'19940623'`, `'2050/03/29'`, `'now'`, `'today'`). Date strings are now read in the session time zone, which Pomm sets to PHP's default time zone (`connection:configuration` / `timezone`): the result is the same unless that setting is overridden. `'now'` is the start of the current transaction, as in PostgreSQL.

NAN / INF, arrays and non Stringable objects raise a `ConverterException` in the three converters.

To find the values concerned before upgrading, look for writes to integer, boolean and date columns fed by untyped data (request or import values, test fixtures) or by numbers written as booleans (`$x ? 1 : 0`): they now fail loudly instead of storing a wrong value. Parameters without a type hint (`$*`, `$1`) never went through these converters and are unchanged.

## 9. `PgBackedEnum` is replaced with `PgEnum`

`PgEnum` converts both backed enums (a PostgreSQL label maps to the case with the same value) and pure enums (to the case with the same name), the rule Foundation already follows when it turns an enum into a value. `PgBackedEnum` is kept as a deprecated subclass of `PgEnum`, still restricted to backed enums and returning `?\BackedEnum`. It raises a silenced `E_USER_DEPRECATED`, reported by debug tools and deprecation handlers, and will be removed in 6.0: rename it where it is registered.

```php
// 4.x
->registerConverter('Status', new PgBackedEnum(Status::class), ['status', 'public.status'])
// 5.0
->registerConverter('Status', new PgEnum(Status::class), ['status', 'public.status'])
```

It fixes two outputs of `PgBackedEnum` that were invalid:

| Method | Value | 4.x returned | 5.0 |
|---|---|---|---|
| `toPg()` | `Status::A` | `a` (invalid in an array or a composite type) | `status 'a'` |
| `toPgStandardFormat()` | `null` | `'NULL::status'` (rejected by PostgreSQL) | `null` (SQL NULL) |

- Code calling these methods directly and adapting their output (adding quotes, testing for `'NULL::'`) must drop that adaptation.
- A subclass of `PgBackedEnum` overriding `toPg()` also changed the `$*::status` parameters, since `toPgStandardFormat()` called `toPg()`. Extend `PgEnum` and override `toPgStandardFormat()` too.
- `PgEnum` accepts a raw value besides the cases when writing (`'a'`, `2` / `'2'` for an int backed enum, `'Active'` for a pure enum, or a `Stringable` giving one of them), so code writing raw values can register it without changing its writes. An unknown value raises a `ConverterException`.
- For an int backed enum, a label matches only the value as the case writes it (`'2'` for `2`), so every label read can be written back. `'02'`, `' 2'` or `'2.0'`, which PHP converted to `2`, raise a `ConverterException`, as `'two'` does (it used to raise a `TypeError`).
- Error messages change: `Value "x" not found in enum "Status".`, `Enum "X" does not exist.`, `"X" is not an enum.`, and for `PgBackedEnum` given a pure enum, `"X" is not a backed enum: use PgEnum.`

## 10. Geometric types write the given type and all their digits

`PgPoint`, `PgBox` and `PgCircle` write the value's text given to the type, as the other converters do: `point('(1,2)')`, `box('((1,2),(3,4))')`, `circle('<(1,2),3>')` instead of `point(1,2)`, `box((1,2),(3,4))`, `circle(point(1,2),3)`. The text is escaped by the connection, as for ranges, so `toPg()` needs the session's connection (opened on first use).

- For a domain over one of these types, the domain is now written, not the base type: its constraints are checked, so a value they reject, which used to be stored, raises an error. A domain over `circle` failed before (no function of that name).
- The coordinates and the radius are written with the digits needed to read them back (at most 17), as `PgFloat` does: 1/3 is stored `0.3333333333333333`, not `0.33333333333333`. `Point`, `Box` and `Circle` turn into this text too.
- `INF`, `-INF` and `NAN` are written `Infinity`, `-Infinity` and `NaN` (INF wrote invalid SQL), and these values are read back instead of failing.
- `Point`, `Box` and `Circle` refuse a description holding anything else than their numbers (`'(1,2) junk'`, `'xInfinity,1'`, `'1-2,3'`, a radius `'abc'` that was read `0`) with an `InvalidArgumentException`, which the converters turn into a `ConverterException`. They read PostgreSQL's usual input forms, which were partly refused: `(1,2)` and `1,2` for a point, `((1,2),(3,4))`, `(1,2),(3,4)`, `(1,2,3,4)` and `1,2,3,4` for a box, `<(1,2),3>`, `((1,2),3)`, `(1,2),3`, `<1,2,3>` and `1,2,3` for a circle, with spaces anywhere, and the special values in any case and with a sign (`inf`, `+Infinity`, `nan`). Like PostgreSQL, they refuse a number out of float8's range (`1e400`, `1e-400`) and a negative radius. Hexadecimal numbers and the mismatched delimiters PostgreSQL tolerates (`<(1,2),3)`) are not read.
- Code comparing `toPg()` output or `(string) $point` with a fixed text must expect the new text.
- `PgBox::toPg()` declares `string $type`, as `PgPoint::toPg()` and `PgCircle::toPg()` already did (it was left untyped by mistake): a `null` type, which wrote `box`, raises a `TypeError`; a `Stringable` type name is converted only in a file without `strict_types`.
- `PgCircle::getPointConverter()` is no longer called: a subclass overriding it to change how the center is written must override `Point::__toString()` or `toPg()` instead. Such a subclass gets a silenced `E_USER_DEPRECATED` when it is built, reported by debug tools and deprecation handlers. The method is deprecated and will be removed in 6.0.

## 11. Values Pomm cannot send to an untyped parameter are refused

Pomm converts only `$*::type` parameters. A `$*` without a type, or a numbered `$1`, is turned into text by pgsql itself. `SimpleQueryManager` and `PreparedQuery` now check these values:

| Value | 4.x sent | 5.0 |
|---|---|---|
| array | `'Array'`, with a PHP warning | `ConverterException` |
| object PHP cannot turn into text (`DateTime`, `stdClass`...) | PHP `Error` | `ConverterException` |
| resource | `'Resource id #N'` | `ConverterException` |
| `bool`, `float` | `'1'` / `''`, the float with PHP's `precision` digits | unchanged, with a silenced `E_USER_DEPRECATED` |

`null`, strings, integers, `Stringable` objects, other objects PHP turns into text (`GMP`) and enums are sent as before. Each position is noticed once per value kind (`true`, `false`, float) for a prepared query, and for a query sent through `SimpleQueryManager` (the 100 most recently sent queries are remembered).

To fix a refused or noticed value, write the parameter `$*::type` (with `$*` for every parameter of the query, since Pomm numbers them), or pass the value already converted to a string, for instance for the `$*` that `Where::createWhereIn()` writes. The notices are silenced: PHP's default handler ignores them, while debug tools, deprecation loggers and PHPUnit's `ignoreSuppressionOfDeprecations="true"` report them. An error handler that throws on every error without checking `error_reporting()` ignores the `@` and therefore throws on these notices, as on any silenced deprecation.

## 12. Arrays and composite types are read as PostgreSQL writes them

`PgArray::fromPg()` and `PgComposite::fromPg()` used to split the text on its commas and strip its quotes and backslashes without following PostgreSQL's rules. They now read it as PostgreSQL does:

- An array element holding a quote, a comma, a brace or a backslash, and a composite field holding a quote, a comma, a parenthesis or a backslash, are read back as they were stored. They could be cut, merged with the next one or have their backslashes removed.
- An array element `'NULL'` is the string `'NULL'`: only an unquoted `NULL` is SQL NULL. It used to be read `null`.
- An empty composite field is SQL NULL and is read `null`; `""` is an empty string. A text field that is NULL used to be read `''`.
- A multidimensional array is read as nested arrays (`{{1,2},{3,4}}` gives `[[1, 2], [3, 4]]`); it used to give elements such as `'2}'`. Sub-arrays that are all empty read as an empty array, as PostgreSQL reads them. An array with lower bounds other than 1 (`[0:1]={1,2}`) is read as a list starting at 0.
- A `box[]`, or an array of a domain over `box` converted by `PgBox`, is read and written with `;` between elements, as PostgreSQL does.
- A text that is not an array or composite literal, an empty text included, or a composite with another number of fields than its structure, raises a `ConverterException`. It used to give wrong values or a `ValueError` (an empty text gave the array `[null]`). A NULL value is `null`, never `''`: a row converter must pass `null` for a NULL field.

Writing a multidimensional array changes too:

- `$*::int4[][]` is recognised as a two-dimensional array parameter (only one `[]` was).
- The number of dimensions comes from the data. A flat array given for `$*::int4[][]` is still a one-dimensional array, which PostgreSQL accepts; `toPg([null], 'int4[][]')` now stores `{NULL}` instead of `{}`, as the text form always did.
- The shape is checked as PostgreSQL checks it, with a `ConverterException` instead of an SQL error: sub-arrays of different sizes (`[[1, 2], [3]]`, `[[1, 2], []]`), values next to sub-arrays (`[[1], 2]`), and a `NULL` sub-array next to one with elements (`[[1, 2], null]`). `toPg()` takes a `NULL` sub-array as an empty one, as `ARRAY[]` does; the text form of a parameter refuses it, as an array literal does.
- PostgreSQL gives an array column the same type (`int4[]`) whatever its number of dimensions, so a nested PHP array is a sub-array whatever the number of `[]`: `[[1, 2], [3, 4]]` read from an `int4[]` column is written back with `int4[]`. It used to raise a `ConverterException` from the element converter.
- The exception: elements whose PHP value is an array (`jsonb`, `hstore`, `ltree`, a composite type). Their converters implement `ArrayValueConverterInterface`, so a PHP array is one element, and the type must give every dimension (`$*::jsonb[][]`). A custom converter taking PHP arrays as values must implement it too, or its arrays are written as sub-arrays.

Code that worked around the former reading (turning `null` back into `'NULL'`, unescaping backslashes, reading `''` for a NULL text field) must drop the workaround.

## 13. `connection:persist` works as documented

`connection:persist` was applied the wrong way round since it was added: `true` opened a new connection (`pg_connect()` with `PGSQL_CONNECT_FORCE_NEW`) and `false`, the default, a persistent one (`pg_pconnect()`). It now does what its name and the documentation say:

- **Default (`false`)**: a new connection for each session, closed with it. An application that did not set the option used persistent connections without knowing it; it now opens one connection per request, as Pomm did before the option existed.
- **`true`**: a persistent connection, kept by the PHP process and reused. Pomm resets it when a session closes it and again when a session opens it, for a session that died without closing: it rolls back a transaction left open, runs `DISCARD ALL` (prepared statements, advisory locks, `LISTEN`, temporary tables, settings) and drops the notifications already received: two more round trips per session. The reset on close is done at best (a query still running is cancelled; a failure is ignored): what a session that died left stays on the connection until the next one opens it, and in a long-running worker a transaction or a lock can wait for the next job, so keep the default there. Run one session per DSN at a time in a process: sessions on the same DSN share the connection, hence one transaction, and opening one resets the others. Consider `pgsql.auto_reset_persistent`, so that a connection the server closed (restart, timeout) is reopened. See the [PHP caveats](https://www.php.net/manual/en/features.persistent-connections.php).

Who set `connection:persist: true` to get new connections (as the 5.0 test helpers did) must remove it or set it to `false`. Who relied on the persistent connections of the default and wants to keep them must set it to `true`.

## 14. Mixed case type names are quoted

Converters write the type name in SQL (`Status 'a'`, `NULL::Status`, `ARRAY[...]::Status[]`). PostgreSQL folds an unquoted name to lower case, so a type created as `"Status"` was not found. A name part mixing upper and lower case letters is now quoted (`"Status"`, `public."Status"`, `"Status"[]`; since 5.1.0, `"public"."Status"`, see below).

- A name that only worked through folding now fails where a converter writes it (the type given to `toPg()`, model structures): if the type was created as `myenum`, give `myenum`, not `MyEnum`. `$*::type` parameters are not affected: the query is sent as written.
- Register converters under the name PostgreSQL reports, without quotes (`STATUS` for a type created as `"STATUS"`). Where a converter writes the name, a name PostgreSQL would fold although it needs quotes (`"STATUS"`, a keyword such as `"order"` or `"int"`) must be given quoted. In 5.0, the converter is looked up by the name as given: register it under the quoted spelling too (`'STATUS', '"STATUS"'`). Since 5.1.0, the quoted spelling (`"STATUS"`, `"public"."my_type"`) and the name with or without `pg_catalog` find the converter registered under the name PostgreSQL reports.
- Since 5.1.0, a name qualified by its schema, as the Inspector reports the types outside `pg_catalog`, has every part quoted: `public.ORDER` gives `"public"."ORDER"`, `user.account` gives `"user"."account"`. For a lower case name, only the SQL text changes: a test comparing it must be updated. A qualified name relying on folding (`PUBLIC.MY_TYPE` for `public.my_type`) must be given in lower case.
- Since 5.1.0, a name without schema is also quoted when PostgreSQL cannot read it unquoted (`my-enum` gives `"my-enum"`), or when it holds an ASCII upper case letter and a non-ASCII character (`ÉTAT` gives `"ÉTAT"`): PostgreSQL folds ASCII letters only, so such a name is meant as written. A name that relied on that partial folding (`ÉTAT` for a type PostgreSQL stores as `État`) must be given as PostgreSQL reports it (`État`). This assumes a UTF-8 database: in a single-byte encoding such as LATIN1, give a name holding a non-ASCII upper case letter quoted. Names of ASCII upper case letters, digits, `_` and `$` only, starting with a letter or `_`, are still written unquoted, as they can be keywords (`TEXT`, `INT4`).
- A custom converter that writes a type name can quote it the same way with `PgTypeName::quote()`.

## 15. Some converters need an open connection to write a value

`toPg()` now escapes through the connection, as `PgString` always did, the values it writes into the SQL: several converters wrote them unescaped, which allowed SQL injection, or now pass a string unchanged to PostgreSQL (section 8). Calling `toPg()` with a session whose connection cannot be opened now fails:

- always for `PgJson`, `PgLtree`, `PgHstore`, `PgEnum`, the range converters and the geometric converters;
- for `PgInteger`, `PgFloat`, `PgBoolean` and `PgTimestamp`, unless the value is of the converter's own type: an `int` for `PgInteger`, a finite `int` or `float` for `PgFloat`, a `bool` for `PgBoolean`, a `DateTimeInterface` for `PgTimestamp`. Any other value the converter accepts (a string, a float given to `PgInteger`, `NAN`) goes through the connection.

Parameterized queries (`toPgStandardFormat()`) are not affected.

## 16. `Inspector::getTableFieldInformation()` never returns null

It always returned an iterator, empty when the relation has no field or does not exist, but declared `?ConvertedResultIterator`. It now declares `ConvertedResultIterator`:

- A `null` check on its result can be dropped; test `isEmpty()` instead.
- A subclass of `Inspector` overriding the method must drop the `?` from its return type, or PHP refuses to load it.
- `is_primary` is `false`, not `null`, for the fields of a table without primary key. The declared row shape now lists `position` (the column number), which the rows already held.

## 17. `ResultHandler::fieldExist()` looks up the exact field name

`fieldExist()` gave the name to PostgreSQL's lookup unquoted, which folds it to lower case, while the methods reading a field by name (`getFieldType()`, `fetchColumn()`, the converted iterators) look up the exact name. It now looks it up as they do, so it answers `true` exactly when reading the field works:

- `fieldExist('Mixed')` finds a field named `Mixed` (it answered `false`); `fieldExist('LOWER')` no longer finds a field named `lower`, nor `fieldExist('"Mixed"')` the field `Mixed`. Give the name as the result reports it.
- A value that cannot be a name (an array, an object that is not `Stringable`) gives `false` instead of a `TypeError`.

A field whose name holds a double quote (`a"b`) can now be read by its name. Code that worked around it by giving the quote doubled (`getFieldType('a""b')`) must give the name as the result reports it.

## 18. `Inspector::getTypeEnumValues()` returns an empty array for an enum without label

Since 5.1.0, an enum created without label (`create type e as enum ()`) gives `[]`, not `null`: `null` now only means the oid is no type, or a type that is neither an enum nor a domain over one. Code using `null` to detect an empty enum must test `=== []`.

## 19. `Inspector::getPrimaryKey()` gives the key columns in their declared order

Since 5.1.0, the columns come in the order the primary key declares them, which is also the order of the key's index. They came in reverse column order: for `primary key (with_complex_pk_id, another_id)` on columns declared in that order, it gave `['another_id', 'with_complex_pk_id']` and now gives `['with_complex_pk_id', 'another_id']`. Columns the key `INCLUDE`s are still left out.

Code relying on the old order, such as code generated from it or tests comparing it, must follow the new one. Code using the list as a set of names, or as keys to look values up, is not affected.

## 20. The `Inspector` reports type names that read back as the same type

Since 5.1.0, `getTableFieldInformation()` (`type`), `getCompositeInformation()` (`type`) and `getTypeCategory()` (`name`, which 5.0 never gave, as the method failed on every call) report a type name in one form, which `PgTypeName::quote()` writes in SQL as the same type (a pseudo-type such as `any` aside: no value has it) and `PgArray::getSubType()` reads as an array only when it is one:

- The array of a type outside `pg_catalog` is reported `schema.type[]`, not `schema._type`, which `PgArray` did not read as an array. The arrays of `pg_catalog` keep their name (`_int4`), but that of `"char"` (see below).
- `getCompositeInformation()` qualifies a type outside `pg_catalog` by its schema (`public.my_type`, not `my_type`), as `getTableFieldInformation()` does.
- A schema or type name holding a dot, a double quote, an ASCII space or control character, or one of `'():;,[]` is quoted, its double quotes doubled (`public."my.type"`): such a name could not be split back. A schema starting with `_` is quoted too (`"_private".my_type`), as `getSubType()` read `_private.my_type` as an array. No other schema or type part is quoted (`public.MyType`).
- PostgreSQL's internal `"char"` type is reported `"char"` (its array `"char"[]`), not `char`, which written in SQL is `character(1)` (`bpchar`).

Code comparing these names, or using them to look up a converter, must expect the new ones: a converter registered under `schema._type`, under an unqualified composite field type or under a name now quoted (`public.my.type` for `public."my.type"`) is no longer found: register a converter under the name as the `Inspector` reports it, quoted parts included (section 14 applies to names without schema). Looking up the converter of a `"char"` field needs no change: `PgString` is registered under `char`, the name of that type in `pg_type`, which the `ConverterHolder` finds under `"char"` too since 5.1.0 (section 14). A name `char` kept from 5.0, as in a generated structure, still writes `character(1)`: generate it again to get `"char"`.

Code that turned `schema._type` into `schema.type[]`, as the model manager's structure generator does, must no longer rewrite a name qualified by its schema: it would turn `public._a[]`, the array of `public._a`, into `public.a[][]`. Only the arrays of `pg_catalog` are still reported by their name (`_int4`, but `"char"[]`).

## 21. Result fields are read with the converter of their schema

Since 5.1.0, a result field whose type is outside `pg_catalog` is read with the converter registered under its type name qualified by its schema, if there is one, however the name is spelled: as the Inspector reports it (`b.status`, `public."my.type"`, `"_private".my_type`) or with other parts quoted (`"b"."status"`, section 20). Else, as before, it is read with the one registered under its name alone (`status`). An array of it is read by the array converter as `"b"."status"[]` when its element type is registered qualified, else, as before, as `_status`. Types of the same name in two schemas (`a.status`, `b.status`) can now have their own converters: they used to share the one registered as `status`.

- A type registered both ways with different converters is now read with the qualified one. To keep the former reading, register the same converter under both names. Foundation registers `public.citext` with `String`: a converter registered for `citext` alone must be registered for `public.citext` too.
- The type given to the converter's `fromPg()`, and kept in `ConvertedResultIterator::$types`, is then the qualified name, both parts quoted (`"b"."status"`, `"b"."status"[]`).
- The types of `pg_catalog` are still read by their name alone (`int4`, `_int4`).
- `ConvertedResultIterator` reads the type of a field from its oid (`ResultHandler::getTypeOid()`), no longer through `ResultHandler::getFieldType()`, which is unchanged: a subclass overriding `getFieldType()` no longer changes the converter chosen. The `ConverterHolder` is asked the qualified name first (`hasType('"b"."status"')`): a subclass whose `hasType()` answers for any name now gets that name, not the name alone.
- The types are read from `pg_type` once per database and request (or process, for a worker or a command), where `pg_field_type()` read them once for all databases: a request using several databases makes one query more for each other one. As with `pg_field_type()`, they are read again for a type created since: a type renamed or moved to another schema (`ALTER TYPE`) keeps its former name until then.

## 22. `$*::type` parameters are converted as PostgreSQL reads the type

Since 5.1.0, the type written after a `$*::` parameter is read as PostgreSQL reads it: one or two parts, each unquoted (folded to lower case, ASCII letters only, as PostgreSQL does in a UTF-8 database: in a single-byte encoding such as LATIN1, give a name holding a non-ASCII upper case letter quoted, as in section 14) or quoted (kept as written), then a precision if any, then any number of `[]` or `[n]`. Its value is converted by the converter registered under that name. The type was read up to the first character other than a letter, a digit, `_`, `.` or `"`, quotes removed, without folding:

- `$*::INT4` is converted by the `int4` converter: it failed, no converter being registered for `INT4`. `$*::Status` is converted by the converter registered for `status`, the type PostgreSQL casts it to.
- A quoted part is read whole: `$*::public."my type"` and `$*::public."my.type"` are converted by the converter registered under the name as the `Inspector` reports it (section 20); they were read `public.my` and `public.my.type`. A name holding a `$` or a non-ASCII letter is read whole too (`$*::État` was untyped). A schema starting with `_`, quoted as the `Inspector` reports it (`$*::"_private".my_type`), is no longer read as an array (`_private.my_type`).
- When no converter is registered under PostgreSQL's reading, the type is read as before: `$*::Zstatus` is still converted by a converter registered for `Zstatus` only. When neither reading has a converter, the error names the former one (`public.my` for `public."my type"`): register the converter under PostgreSQL's reading. A type registered under both readings with different converters (`status` and `Status`) is now converted by the one registered under PostgreSQL's reading: to keep the other one, register it under that name too.
- The type given to the converter's `toPgStandardFormat()` is PostgreSQL's reading, quotes included (`"Status"`, `public."my type"`, `int4` for `INT4`), as the `ConverterHolder` finds it since 5.1.0 (section 14).
- A type modifier is dropped and `[n]` read as `[]`, as PostgreSQL does: `$*::numeric(10,2)[]` is converted by the converter of `numeric[]`, `$*::int4[3]` by the one of `int4[]`, spaces allowed (`numeric ( 10 , 2 )`, `int4 []`), the modifier holding numbers, signed or not, strings or names (`numeric(10,-2)`, `geometry(Point,4326)`). They were read `numeric` and `int4`, whose converter was given the PHP array: the conversion failed, in PHP for `int4`, at the server for `numeric`.
- An SQL alias of one word is folded as any name: `$*::INTEGER` is converted by the converter registered for `integer`, where it failed.
- When the session's converter pooler gives no converter for either reading (a converter client registered in the session is found too), PostgreSQL is asked the type written, as its grammar reads it, with `pg_catalog.to_regtype()`: up to eight words after `::`, the most first, each shorter candidate being one more query when the longer one is no type or raises an error (`double precision as x`, then `double precision as`, then `double precision`). `$*::bigint` and `$*::BIGINT` are converted by the converter of `int8`, `$*::double precision[]` and `[][]` by the one of `float8[]` and `float8[][]`, `$*::character varying(10)` by the one of `varchar`, where they raised `No converter registered for type 'bigint'` (`'BIGINT'`, `'double'`, `'character'`). A type of several words ending with `[]` after an unquoted name without schema is asked too, though its first word has a converter: `$*::timestamp with time zone[]` is converted by the converter of `timestamptz[]`, where the `timestamp` converter was given the PHP array; words that are the rest of the query cost the queries but change nothing: when PostgreSQL reads no more than the first word, the type read for it is kept (`cast($*::TEXT as int4[])` is still converted by the converter of `text`, `cast($*::integer as text[])` by the one of `integer`). A type outside `pg_catalog` is named by its schema and its name, quoted (`"public"."my_type"`), or by its name alone (`my_type`) when a converter is registered under it only, as a result field is (section 21), an array by its element type with as many `[]` as written (`[3]` counts as one), one at least (`int8[]` for `bigint array`). That name is given to the converter and returned by `getParametersType()` (`int8` for `bigint`). When no converter is registered under it either, the error is the same as before.
- That costs no query for a type that has a converter, unless it is followed by words and `[]` as above: `$*::timestamp with time zone` is still converted by the converter of `timestamp` (which sends the offset, PostgreSQL casts the value to `timestamptz`), `$*::text as label` by the one of `text`. Otherwise, one query for each candidate tried the first time (three in a transaction in progress: the savepoint, the query, its release) (and the read of the type catalog, if not read yet for the database: section 21), once for a query however many of its parameters are written the same way; the type found is kept per database and words written (`bigint as a` and `bigint as b` are asked apart) for the request (the process, for a worker or a command), even if the `search_path` changes since, and a type dropped since keeps its name, as in the type catalog (section 21); a type not found is asked again at the next query, as is a type created after the snapshot of a `REPEATABLE READ` transaction when the type catalog, read again in it, cannot name it (no other connection read the catalog since). In a transaction in progress, each query is set in a savepoint, released, or rolled back to and released when the text raises an error: the transaction stays usable and no savepoint is left. In an aborted transaction, nothing is asked: the query fails as before. A client without session asks nothing.
- Other text after `::` is read as before by the library: a name of more than two parts (`a.b.c`), a quote not closed before the next `$*`. When no converter is registered under that reading, PostgreSQL is asked as above: `$*::INT4"` (an unclosed quote) is now converted by the converter of `int4`.
- `getParametersType()` asks the session's converter pooler (`ConverterHolder::hasType()`, with the element type of an array) which reading has a converter when the two readings differ; on a client with a session, it also looks the converter of every typed parameter up through the pooler (`getClient()`), to know whether PostgreSQL is to be asked. Called on a client without session, it reads the types without asking PostgreSQL, and now throws a `FoundationException` for such a type, as is a type with a precision, a size or a space followed by `[]` (`numeric(10,2)[]`, `int4[3]`, `int4 []`, read `numeric[]`, `int4[]` and `int4[]`, and `numeric` and `int4` before). When no converter is registered for their element type, they are read as before. Without a `ConverterPooler` registered as `converter`, PostgreSQL's reading is taken, and PostgreSQL is not asked.
