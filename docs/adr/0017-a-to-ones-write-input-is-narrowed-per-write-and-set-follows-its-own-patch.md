# A to-one's write input is narrowed per write, and `set()` follows its own `PATCH`

An update request narrows a to-one to `null` where the server lets an update clear the relation but never re-point it, and to anything but `null` where it can never be cleared. The descriptor records that narrowing for the create request, the update request and the relationship `PATCH` separately, and each generated input takes exactly what its own request does, so `PeopleUpdate::mentor()` takes `null` alone while `PeopleCreate` still takes a person. A narrowed member spells its type out in the write's shape, since the relation's shared `<Type><Rel>Input` alias can only say what one write takes.

## Considered options

The TypeScript codegen types a to-one's `set` from the update request's flags and warns when the relationship `PATCH` narrows differently. Here every relation endpoint already has its own descriptor, so `set()` is typed from the `PATCH` request itself. The two agree wherever a server gates both alike, and `set()` stays exact where the update request leaves the relation out but its relationship endpoint still takes a write.

A `clear()` method in place of `set(null $target)` was not generated: the verb the endpoint advertises is still a `PATCH` of the linkage, and one method per verb is what the rest of the surface does.

## Consequences

- An update input that sets a clear-only to-one to a resource stops type-checking once the client is regenerated. The server already refused that linkage.
- No flag says a write refuses a relation. A relation a request leaves out was already absent from that write's input.
