# MCP: encode empty objects as {}

## Scope

PHP encodes an empty array as `[]`, so every MCP position that is a JSON object
went out as a list when it was empty:

- [x] `ping` (and any handler returning nothing) - `"result":[]` -> `"result":{}`
  (`McpProtocol::encodeResponse`)
- [x] a tool with no parameters - `"properties":[]` -> `"properties":{}`, and an
  empty property schema (any value) -> `{}` (`McpSchema::forWire`, used by
  `tools/list`; the stored schema keeps arrays, which argument validation reads)
- [x] empty notification `params` -> `{}` (`McpProtocol::encodeNotification`)
- [x] the HTTP routes sent the reply through `json_decode` and out again, which
  turned every `{}` back into `[]` (and `/__dev/mcp` pretty-printed it). Both
  route sets now share `McpServer::applyHttpOutcome`, which sends the encoded
  text as `application/json`. Same shape as #465's helper, so the two PRs
  converge on one function.
- Not global: no `JSON_FORCE_OBJECT`. Real lists (`tools`, `resources`,
  `content`, `required`, `enum`) stay lists. Capabilities are never empty.

## Parity

Python, Ruby and Node already emit `{}` for each case (dict / Hash / object
literal), so this is PHP-only.

## Tests

`tests/McpEmptyObjectTest.php`, real `Tina4\Server` over loopback, exact bytes:

- [x] ping on app `{path}`, `{path}/message`, `/__dev/mcp`, `/__dev/mcp/message`
- [x] no-param tool lists `"properties":{}`
- [x] empty property schema `{}`, `required` stays a list
- [x] tools/list with zero tools stays `"tools":[]`
- [x] no-param tool still validates and runs
- [x] notification params `{}` when empty, absent when null

## Mutation proofs

| Mutation | Result |
|---|---|
| result encoded raw | red (4 ping routes) |
| inputSchema not through forWire | red (2) |
| empty property schema left `[]` | red (1) |
| helper decodes and re-sends | red (6) |
| dev routes on the old decode + json() closure | red (2 dev routes) |
| global JSON_FORCE_OBJECT | red (3, incl. the real-list control) |
| notification params raw | red (1) |

## Commits

- `mcp: encode empty objects as {}`
