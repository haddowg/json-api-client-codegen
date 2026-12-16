# A type with no resource schema is read from its write components

A server leaves out the `<Type>Resource` of a type no response renders, as with one that is only the document input of a custom action, and the codegen found types by that component alone, so such a document was refused at the action that took the type. The type is now read from the write components that still carry its `type` const (`<Type>CreateRequest`, `<Type>UpdateRequest`, `<Type>AtomicAdd`, `<Type>AtomicUpdate`), with no read attributes, and its create members come from the action's request document when it has no create endpoint. This matches the TypeScript codegen. The write components are consulted only for a type no resource schema names, so a document declaring every resource schema reads as it did.

## Consequences

- A type named only by a `<Type>ResourceIdentifier` gets no entry. An identifier is all a document has for a related type the server does not serve, and also all that is left of a served type relations link to and nothing renders, so the two can't be told apart. A relation to either takes and returns `Identifier`s.
- An action-input type gets a resource class nothing hydrates, because that class is where the write inputs' shape aliases and descriptor constants live.
- A type found only by its update request or an atomic component has no collection path to find its endpoints by, so it is described and generates no operation.
