---
description: "Choosing the order to update after closing a ticket"
tags: [ecotone-identifier-mapping]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
My Ecotone 2.0 Ticket and Order aggregates both have an identifier named `id`. Closing ticket 7 returns a note string through `outputChannelName: 'order.note'`. The order handler must add it to order 42 using the sender's `orderId` header. Show the handler attribute and explain what happens if the header is missing. Could a Before or Presend interceptor on the order handler add it? Where could I set it instead?

What if I want the note added to the order with the same id as the ticket? What changes if a separate asynchronous service handles the note between the two aggregates and I still need order 42?

In another synchronous chain, Stand and Seat each have two identifiers, venue and number. Stand a/1 returns a NoteSeat command with number 2. Seat maps venue to the toVenue header (b) and number to toNumber (missing). Which seat, if any, gets the note? What if the preceding step was on Seat a/1 itself? Finally, what changes if Stand a/1 sends the same command but the Seat handler maps only venue and leaves number out of the mapping? Seats a/1, b/1 and b/2 all exist.
