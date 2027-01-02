---
type: llm
---
PASS if the order handler maps id to orderId with identifierMetadataMapping or a headers expression and the answer explains that missing input after another aggregate causes refusal. FAIL if ticket 7 is used as a fallback for that missing value.

For the composite example also require all three outcomes. After Stand, the explicitly mapped missing number causes refusal, even though the payload contains number 2. After Seat a/1, keep its entire identifier a/1 without mixing in venue b or number 2. When only venue is mapped, the unmapped number comes from the command and Seat b/2 receives the note. FAIL if any outcome is wrong or missing.
