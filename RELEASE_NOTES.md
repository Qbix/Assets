# Assets release notes

## Changes made for the Calendars app (December 2026)

These changes sit on top of upstream commit `155e3f7`. Each one is also described in README.md and LLM.md.

### Added

- `Assets_Credits::pricingAdjustment($stream, $userId, $needCredits, $extra)`, an extension point for prices that depend on who is buying and when. An app registers a handler for the event `Assets/credits/pricingAdjustment` under `Q/handlersAfterEvent`. `Assets::pay()` applies the result after the plan and referral discounts, and `getPaymentsInfo()` passes what the user already paid as `extra['paid']`, so a rule that has stopped applying does not ask a customer who paid under it for the difference. Without a handler the price is unchanged.
- `Assets::GROUP_DISCOUNT` (`GroupDiscount`) and `Assets::REVIEW_REFUND` (`ReviewRefund`), reasons for a refund of part of a payment while the customer stays on the paid stream, and `Assets_Credits::partialRefundReasons()`, which lists them. The `Assets.credits.partialRefundReasons` config replaces the list.
- `Assets_Credits::getPaymentsInfo()` returns `conclusion['refunded']`, the sum of those partial refunds since the user last left the stream.

### Changed

- The service dialog of `Assets/service/preview` shows the Calendars tool `Calendars/relatedParticipantLabels` when the tool is registered and `Assets.service.relatedParticipants` has an entry, and saves `relatedParticipantLabels` and `dropOff` with the service (an edit clears them with `clearAttribute` when the editor's value is empty). The picker of required participants names its entry after the plural words of the service's set. The picker's markup uses `data-streamType` and prints `label` (the stream type name by default); `ServicePreview.css` selects `div[data-streamType]`.
- `Assets_Credits::refund()` records nothing and returns when the amount is zero or less. A cancellation that is too late for any refund produces such an amount.
- `Assets::pay()` is documented as able to throw. The `autoCharge` and payment-intent paths throw, and so does a CLI run without a session. The README and LLM.md used to say it never throws.

### Fixed

- The required-participants picker of the service dialog put the key of the config entry in `data-streamName`, while `Calendars/event` reads and restores `requiredParticipants` by stream type and the saved list held that key. The picker now stores the stream type in `data-streamType`, so the choice reaches the event. A service saved earlier with a key that is not a stream type keeps that value and will not match until it is saved again.
- `Assets_Credits::transfer()` read the receiver's balance through the row cache. A payment made earlier in the same request left a stale balance in the cache, and the transfer wrote it back over that payment. The read now bypasses the cache.
- The referral discount in `Assets::pay()` called `Streams_Participant::extra()`, which does not exist. The catch around it swallowed the error, so a user who already had a participant row on the stream (for instance one booking again after cancelling) lost every discount. It now reads `getExtra('Streams/invitingUserId')`, the key `Streams_Invite` writes, and falls back to `invitingUserId`.
