# 72 — The preview chat through `AiGenerator` (0.7)

> **Status:** Merged, not released. Agreed with Sten, 2027-01-01.
> **Context:** the last AI call the form side makes by itself ([39](39-conversational-preview-exploration.md),
> [48](48-aiformaction-routing.md)). Done before repeaters ([66](66-repeater-target-fields.md)), so they have one
> call path to work with.

## Design

```php
AiGenerator::make()->…->continueConversation($conversationId, 'Make it shorter', $files)   // GenerationResult
```

- A single call on the generator of the first one: its prompt is the instruction, the message the new turn.
  Returns the full answer again, with `_message`, and the conversation's id.
- No id: a new conversation for the user. An id without a user continues it all the same.
- `$files` go with this message. The generator's own `attachments()` are not sent again: the conversation
  has them.
- Refused on a batch run, like `conversational()`.
- It doesn't check whose conversation it is; the docs say so.
- `AiFormAction` calls it with the generator of `buildPipelineGenerator()`, so an override of that method now
  counts for the chat too. For the user nothing changes, files included: the action's own go along every turn. Someone signed out
  in the middle of a chat no longer continues it, as before.
- Removed, as nothing calls them any more: `configureAgent()`, `resolveAiCallParams()` and
  `applyGenerationOptions()` (all protected).

**Not included:** opening an earlier chat again. Per record or per user, and for how long, is still to decide.
