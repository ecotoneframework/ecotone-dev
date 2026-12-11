---
description: "Enforcing a seat limit with an immutable decision model"
tags: [ecotone-event-sourcing]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
I'm building a Laravel app with Ecotone 2.0 Enterprise and the DBAL event store. A course has a capacity, set by a `CourseDefined` event (`courseId`, `capacity`), and students enrol with a `StudentEnrolled` event (`courseId`, `studentId`). Both events carry the course id.

I need an `EnrolStudent` command handler that refuses the enrolment when the course is full, also when two students enrol at the same moment, without making the course an aggregate. Our team keeps every domain object immutable, so the object holding the capacity and the seats taken must be a `final readonly class`.

Write the events, the command, that readonly class and the handler. Don't ask questions.
