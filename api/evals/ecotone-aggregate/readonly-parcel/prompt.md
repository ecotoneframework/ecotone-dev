---
description: "Writing an immutable state-based Parcel aggregate that publishes events"
tags: [ecotone-aggregate]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
I'm building a Symfony app with Ecotone 2.0. Our team keeps every domain object immutable. I need a `Parcel` aggregate declared as a `final readonly class`; we store its current state in the document store, not its events.

`RegisterParcel` creates it for a parcel id; `ShipParcel` marks it as shipped and does nothing when it already is. Other parts of the app need to know when a parcel was registered and when it was shipped.

Write the aggregate, the command classes and the event classes. Don't ask questions.
