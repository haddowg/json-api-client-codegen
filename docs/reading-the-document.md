# Reading the document

How each part of a `haddowg/json-api` OpenAPI document becomes generated code. The surface itself,
and the runtime under it, are described in the
[client's documentation](https://haddowg.github.io/json-api-client/).

## Types

A type is a `<Type>Resource` component, read by the `type` const it declares. A server leaves that
component out for a type no response renders, so a type with none is read from the write
components that still carry its `type` const: `<Type>CreateRequest`, `<Type>UpdateRequest`,
`<Type>AtomicAdd` and `<Type>AtomicUpdate`. Such a type has no read attributes, and its relations
are the ones its writes take. A document declaring every resource schema reads exactly as it did,
because the write components are consulted only for a type no resource schema names.

A type that is only the document input of a custom action has no create endpoint, and its create
members are read from the action's request document. It gets its `<Type>Create` and
`<Type>CreateBuilder` and nothing that needs an endpoint: no accessor on the client, no handle, no
update input.

A type named only by a `<Type>ResourceIdentifier` is not a type of the client. An identifier is
all the document has for a related type the server does not serve, so a relation to it reads and
writes plain `Identifier`s.

A singleton's related and relationship paths carry no `{id}`, so they are kept out of the search
for each type's collection path.

## Pagination

The page schema's `x-paginator` stamp decides the strategy and the wire key for each role. Without
a stamp, only the canonical member names are recognised: `number` and `size`, `offset` and `limit`,
a cursor bound with an optional `size`, and a lone `number` for a fixed page. An unknown strategy,
any other unstamped member set, or an unstamped menu generates that endpoint unpaginated with a
warning. In a menu, an unreadable default arm unpaginates the collection; any other unreadable arm
is just not offered. A malformed stamp, such as a `strategy` that is not a string, is an error.

## The error catalogue

Error codes are read off the error documents. `ErrorDocument`, each `ErrorDocument<NNN>` and each
narrowed `ErrorDocument<NNN>With<Suffix>` offer shapes as `errors.items.anyOf` references after the
generic `Error`; a shape narrows `Error` in an `allOf`, pinning `status`, requiring at most one
`source` member (`pointer`, `parameter` or `header`) and optionally declaring a closed `meta`.
Each `const` branch of its `code` is a code, carrying its title and description. A code's example
`detail` is the `detail` of the error in its `components.examples` entry. A code the narrowed
documents offer and its status's shared document does not is scoped, and the operations whose
responses point at those documents are recorded on it.

A shape that does not narrow `code` to `const` branches, as a document cataloguing one component
per code does, is refused with the pointer it was reading.

## Sort families and structured lists

A `sort` parameter's fixed keys come from its `enum`, or from the `enum` branch of an `anyOf` when
it also accepts families of keys by prefix. Each family in `x-sort-families` becomes a
`sortBy<Prefix>(string $suffix, bool $descending = false)` that checks the key against the family's
pattern, and `sortRaw()` accepts a key of any family.

A `fields[<type>]` parameter's members are read the same way, from its `enum` or from the `enum`
branch of an `anyOf` that also matches keys nested in an attribute by `pattern`. The nested keys
are not generated, so the checked `fields()` takes the type's own members.

A list attribute whose `items` is an object reads as a list of array shapes, each element narrowed
member by member, and one whose `items` is a `oneOf` as a list of the union's branch classes (see
below). An element of the wrong shape throws `MalformedDocument`.

A member an object value lists in `required` is one the server always renders, `null` included.
The reader throws `MalformedDocument` when one is absent, even where its value may be `null`.

A reference to an enum or a named shape carries the target's `type` beside it, with `null` added
where the use is nullable. The reference is still read as the reference: a nullable enum is the
enum or `null`, and a discriminator drawn from an enum is selected by the `const` beside it.

## Deprecation

Anything the document marks `deprecated` gets `@deprecated` on every generated member that reads,
writes or calls it: an attribute's accessor and setters, a relation's accessors and setters, an
operation's or action's method, a filter's `where…()` and a sort family's `sortBy…()`. Sort keys
in `x-deprecated-sorts` are named in a sentence on `sort()`, since a literal token carries no tag.
A type whose every endpoint is deprecated gets the tag on its client property.

## Attribute unions

A `oneOf` attribute whose branches are objects reads as one generated class per branch, and its
accessor returns their union, so a caller narrows it with `instanceof` or `match`. The branch a
value belongs to is found one of two ways:

- **By a discriminator.** A `oneOf` with a `discriminator` picks the branch whose `const` the
  discriminator member holds, and each branch class carries that value as a constant.
- **By a signature.** A `oneOf` without one picks the branch whose signature the value carries:
  a member that branch requires and no other branch declares. Each branch class is named by the
  branch's `title`. A value carrying no branch's signature, or two, is a `MalformedDocument`.

A `oneOf` whose branches can't be told apart either way, because a branch is not an object or has
no signature, reads as `mixed`. On writes each union is a plain union of its branches' array
shapes, such as `array{radius: int}|array{width: int, height: int}`. The shapes are not sealed,
because a union of sealed shapes collapses into one all-optional shape in PHPStan, so a value
mixing two branches passes static analysis and is rejected by the server.

## Values of several types

A schema whose `type` lists several JSON types keeps every one of them. Core projects a primitive
`Union` field this way, so `["string", "number", "boolean"]` reads as `string|float|bool`, and a
list of them as `list<string|float|bool>`. A number reads as a float, as a `number` attribute's
does, unless the schema also lists `integer`, which keeps an integer an int. Each keyword narrows
only values of its own type, as JSON Schema defines it: a `minLength` of 1 makes the string
`non-empty-string` and leaves the number alone, and a `maxLength` becomes a sentence about strings.
A `format` holds only for the strings too, so a date format there is stated rather than coerced
into a `\DateTimeImmutable`.

Scalars beside an `array` or an `object` read as whichever the value is, by its JSON type, with the
list or the object narrowed as one of its own would be. A `oneOf` or `anyOf` whose branches each
take JSON types no other branch takes reads the same way, which is how core projects a union
whose member carries an `enum`. A value of none of the listed types is a `MalformedDocument` where
the member is required, and is dropped from a nested object or list where it is optional. Writes
take a value of any of the types.

## Constraints, scopes and safety

Constraints narrow PHPDoc types where PHPStan can state them exactly, and the native type never
changes:

- integer bounds become `int<min, max>`, or `positive-int` for a floor of 1;
- a `minLength` of at least 1 becomes `non-empty-string`;
- a `minItems` of at least 1 becomes `non-empty-list`.

Any other constraint (`pattern`, `format`, `maxLength`, `multipleOf`, `uniqueItems`, a `number`'s
bounds), and a page member's `default`, becomes a sentence in the accessor's or setter's docblock.
Members of nested objects and tagged-union branches are narrowed but get no sentence.

An operation that needs OAuth scopes states them in one docblock sentence, for example "Needs an
access token granting the `articles:read` and `people:read` scopes." The scopes come from the
operation's `security` (or the document's) under the `oauth2` scheme. An action's declared
`x-safety` flags (`readOnly`, `destructive`, `idempotent`) are stated the same way, for example
"The server declares it destructive." None of these is checked at runtime.

## Operation examples

Each generated operation method closes its docblock with an `@example` quoting the operation's
request body example when it has one, else its first success response's, as pretty-printed JSON.
An example longer than 60 lines is left out rather than truncated. Error responses are not quoted,
since their examples are shared across operations. A `*/` inside a string value is written as
`*\/`, which JSON reads as the same slash, so the quoted example still parses.

## Custom actions

A raw (non-JSON:API) media type is read as one of these kinds, by its schema first and its media
type second:

| Kind | Decided by | Response type | Request type |
|---|---|---|---|
| binary | `format: binary`, or nothing else matches | `StreamInterface` | `StreamInterface\|string` |
| JSON | `application/json` or any `+json` type | the schema's shape | the schema's array shape |
| text | a string schema, or `text/*` with no schema | `string` | `string` |
| multipart | `multipart/form-data` request body | | field array with `FilePart` files |
| urlencoded | `application/x-www-form-urlencoded` request body | | field array |

A JSON response whose schema is an object with members becomes a value class named after its
schema component, falling back to `<Type><Action><Subtype>Body` on a collision. A form's schema
`properties` narrow its field array to an array shape, and `additionalProperties` types any other
field. A form that is an action's only request media type drops the `$contentType` parameter.

An action answering to several methods keeps its name for the preferred one (POST, else the first
of GET, PUT, PATCH and DELETE); each other method is named from the action and the method,
`export` and `exportGet`, `bulk-import` and `bulk-import-put`.

An action that answers with a URL returns the runtime's `ActionLocation`, or a union with its
`200` result when it declares one too. The URL is never fetched.

A request or response document that declares its own top-level `meta` narrows the shared document
beside it in an `allOf`, and is read as the document it narrows. The declared `meta` is not typed, and
a request's can't be sent. An action whose request is a document of `meta` alone is called with no
body.

An action's result is its first 2xx JSON:API document, so one answering `201 Created` with the
resource it created reads that resource as one answering `200` does. An action declaring both a
`200` and a `201` document that name different types is typed by the `200`, with a warning.

A collection action's `filter[…]` parameters become a trailing `array $filter = []`, typed by an
array shape of exactly those filters, each value typed as the collection read types it. The shape
is spelled out on the action rather than borrowing the read's alias, so it stands even where the
read is not exposed. The names, and a structured filter's members, are checked at run time through
the runtime's `FilterGuard`, and the filters are sent as a read sends them.

## Relations, pivots and links

A relation whose linkage is a union is polymorphic even with one member type, and rejects a related
resource of an undeclared type. The union is a `oneOf` discriminated by `type`, or in an older
document an `anyOf`; both read the same. Included resources are read through each relation's
accessor, so a document's typed `included` adds nothing to the generated client. A pivot relation's response fields are read through
`<rel>Pivots()` (or `<rel>Pivot()`) on the parent; a field the response schema does not require
reads as nullable.

The links a type declares are typed through `_declaredLinks()`; every other link is read through
the runtime's untyped `_links()` and `_link()`.

### What each write takes for a relation

The create and update requests are read on their own. A relation a request leaves out is not a
member of that write's input, so setting it there is a static error and an `UnknownAttributeException`
through the array door.

A request may also narrow a to-one's linkage beside the relationship it references, in an `allOf`
whose later entry types `data`. An update that may clear the relation but never point it at
another resource types it `null`, and that write's input takes `null` and nothing else. A write
that never lets the relation be cleared types it without `null`, and its input takes no `null`.
The other write keeps the relation's usual input:

```php
People::create(['name' => 'Ada', 'mentor' => People::ref('2')]);
People::update(['mentor' => null]);               // clears it
People::update(['mentor' => People::ref('3')]);   // PHPStan: argument.type
People::update()->manager(null);                  // PHPStan: argument.type, it can't be cleared
```

A to-one's `set()` is typed the same way from its own relationship `PATCH`, whose request narrows
`data` as the update request does: `set(null $target)` where the server only clears, and no `null`
where it never does. Each update input is the one an atomic batch records, so `$tx->update()` is
narrowed with it.

A filter the server takes as a `filter[<key>][]` list is read through its delimited
`filter[<key>]` parameter. One with no delimited form is left out with a warning, because the
runtime sends a list delimited.

## Atomic operations

The atomic endpoint is the one whose request body declares the `ext="https://jsonapi.org/ext/atomic"`
media type. When the document has one, the root client gets `atomic()`, which runs a batch against
that endpoint's path, and every relation setter on a write input also accepts a `Created` handle of
the related type. Without one there is no `atomic()`, and setters take only resources and
identifiers. Every create and update input implements the runtime's `CreateInput` or `UpdateInput`
whether or not the server has the extension.

## Relationship Queries

A to-many's filters and sort tokens are read from its related read (`GET /albums/{id}/tracks`),
and a read operation that declares the `relatedQuery` parameter supplies the profile URI from its
`x-profile`. A relation that has something to filter or sort by and is a depth-1 include of such a
read gets a `<Type><Relation>RelatedQuery`, holding that vocabulary as its own constants and
aliases, and the read's `withX()` takes a closure over it. The collection query carries those
closures directly; a single read that declares `relatedQuery` gets a `<Type>ReadProjection`,
because the write projection is shared with writes, which do not.

The same class is generated for every to-many whose related read declares a filter or sort, and
that relation's `related()` takes the same closure, sent as the endpoint's own `filter[…]` and
`sort` without the profile.

## Handles on fetched resources

Every resource base whose type has an id-handle gets `_handle()`, which returns that handle over
the fetcher that read the resource. A type has an id-handle when it has a single-resource read,
update or delete, a relation with a relationship handle, or a resource-scoped action.
