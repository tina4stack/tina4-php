# Set Up Tina4 GraphQL Endpoint

Create a GraphQL API endpoint with a schema, resolvers, and the built-in route.

## Instructions

1. Define your types, queries, and mutations on a `Tina4\GraphQL` instance
2. Give each query and mutation its resolver
3. Mount the endpoint with `$gql->register()`; do not write the route by hand

## Schema & Resolvers (`src/app/GraphQLSchema.php`)

```php
<?php

use Tina4\GraphQL;

$gql = new GraphQL();

// Types: [fieldName => typeName]
$gql->addType("User", [
    "id" => "ID!",
    "name" => "String!",
    "email" => "String!",
    "role" => "String",
]);

// Queries: addQuery(name, args, returnType, resolver($root, $args, $context))
$gql->addQuery("user", ["id" => "ID!"], "User", function ($root, $args, $context) {
    $user = (new User())->findById($args["id"]);
    return $user->toDict();
});

$gql->addQuery("users", ["limit" => "Int", "offset" => "Int"], "[User]", function ($root, $args, $context) {
    return (new User())->all($args["limit"] ?? 20, $args["offset"] ?? 0);
});

// Mutations: addMutation(name, args, returnType, resolver)
$gql->addMutation("createUser", ["name" => "String!", "email" => "String!"], "User", function ($root, $args, $context) {
    $user = new User(["name" => $args["name"], "email" => $args["email"]]);
    $user->save();
    return $user->toDict();
});
```

## Route: the built-in one

```php
$gql->register();              // POST /graphql (TINA4_GRAPHQL_ENDPOINT overrides the path)
$gql->register("/api/graphql"); // or a path of your own
```

`register()` mounts one POST route that reads `{"query": "...", "variables": {...}}` sent as
`Content-Type: application/json` and answers the `{"data": ..., "errors": [...]}` envelope.
There is no GET route and no GraphiQL IDE.

The route is **public**. To require a valid Bearer token, chain `->secure()` on the route
`register()` returns:

```php
$gql->register()->secure();
```

Every resolver gets the request as `$context["request"]`; on a secured route the verified
token payload is `$context["request"]->user`.

## Auto-Generate Schema from ORM

```php
$gql = new \Tina4\GraphQL();
$gql->fromOrm(new Product())   // a type, a single + list query, create/update/delete mutations
    ->fromOrm(new Category());  // fromOrm() is chainable
$gql->register();
```

## Run a query in code

```php
$result = $gql->execute('{ users { id name } }');                    // ['data' => ..., 'errors' => ...]
$result = $gql->execute('query ($id: ID!) { user(id: $id) { name } }', ['id' => 1]);
```

## GraphQL Query Syntax Reference

```graphql
# Simple query
{ users { id name email } }

# Named query with variables
query GetUser($id: ID!) {
    user(id: $id) { id name email role }
}

# Mutation
mutation CreateUser($name: String!, $email: String!) {
    createUser(name: $name, email: $email) { id name }
}

# Aliases
{ first: users(limit: 1) { name } next: users(limit: 1, offset: 1) { name } }

# Fragments
fragment UserFields on User { id name email }
query { user(id: 1) { ...UserFields } }

# Directives
query ($showEmail: Boolean!) {
    user(id: 1) { name email @include(if: $showEmail) }
}
```

## Key Rules

- Put the schema definition in `src/app/`, not in routes
- Mount the endpoint with `$gql->register()`; never hand-write a `Router::post("/graphql", ...)`
- Resolvers receive `($root, $args, $context)`; the request is `$context["request"]`
- For protected GraphQL, chain `->secure()` on `register()`: `$gql->register()->secure()`
- Selections are validated: a field the type does not declare is an error, and an object field needs a selection set
