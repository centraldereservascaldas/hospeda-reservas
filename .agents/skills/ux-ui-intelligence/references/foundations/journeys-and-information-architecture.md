# Journeys and information architecture

**Type:** foundation. **Owner:** `UXI-FND-IA`. **Applies:** task flows, journeys, service structure, labels, navigation, findability. **Does not apply:** visual styling without a navigation or content-structure question.

Use this module for task paths, journeys, content structure, navigation, labels, and findability. For the mechanics and states of search controls, use [search and filtering](../components/search-and-filtering.md); this page helps decide where search belongs in the overall findability model.

## Choose the right model

A **task flow** describes a simple linear sequence. A **user flow** captures choices, branches, system responses, and errors. A **journey map** describes experience across phases or channels. A **service blueprint** adds backstage processes and people. Use the least elaborate artifact that answers the design question.

For nontrivial tasks, include actor and trigger, goal, entry points, decisions, required information, system responses, exits, and recovery. Consider interruption, return, permission, stale state, and repeat use when relevant. Draw important failure paths before polishing the happy path.

## Model the service around the task

Separate user goal, business process, interface steps, and backstage dependencies. A service blueprint is useful when handoffs or operational constraints shape the experience; it is overhead for a single simple interaction. Map actors, triggers, user actions, visible system responses, support/help, and failure recovery. Include entry and exit conditions and what survives returning later. A journey map needs evidence and a defined scope; don't fill emotional curves with invented sentiment.

## Inventory content and ownership

Start with the work people need to do or understand, then decide what content and functionality support it. An inventory describes what exists; an audit also judges purpose, quality, currency, duplication, and disposition. For a new product, create the equivalent prospective inventory from user needs rather than inventing a legacy audit. The [Ministry of Justice guidance on site structure](https://websitebuilder.service.justice.gov.uk/designing-your-site/site-structure/) recommends organizing around what people need and expect, auditing format and currency, grouping content around tasks, and avoiding duplicate content.

For each content item or meaningful product destination, capture only fields that affect decisions or ongoing care. A useful working record can include:

- Stable identifier and canonical destination, plus current title, summary, format, and language.
- User need or task served, intended audience, and likely entry points.
- Topic or content type, parent/related items, and any required metadata used to group or retrieve it.
- Owner responsible for accuracy, publishing/editorial contact, and operational dependency where relevant.
- Status such as draft, published, redirected, archived, or retired; last verified date and next review trigger or date.
- Access conditions, audience scope, and any handling constraints that affect whether and how it may be exposed.

Treat this as a working schema, not a mandatory field checklist. Assign one canonical source for facts that change; link to it from multiple task routes rather than maintaining copies. If multiple routes are needed, document their purpose and ensure changes propagate. Define who can create, approve, update, redirect, and retire content. When ownership, access, or freshness is unknown, mark it for resolution rather than silently treating it as current. An audit is useful only if a person or process can act on its findings.

Keep the **content model** (what kinds of things exist and how they relate), **taxonomy** (categories and terms used to classify them), and **navigation** (the routes presented for a task) distinct when they serve different jobs. A content item's canonical parent need not be its only route into the experience. Do not reproduce internal organizational charts in user navigation by default.

Progressive disclosure can keep optional detail out of the way, but do not hide essential requirements or add a forced wizard to work people can complete directly. Each added step needs a user-facing reason such as a dependency, risk control, or comprehension need.

## Choose structure, context, or search

Choose a primary way in based on the task, the user's prior knowledge, the shape and scale of the content, and the cost of a wrong turn. These approaches can coexist; each should have a clear job and lead to the same authoritative destination.

| Approach | Fits when | Watch for |
| --- | --- | --- |
| Hierarchical browsing | People arrive with a broad topic or known parent, categories are reasonably stable, and seeing scope or relationships helps them narrow a choice. | Deep or ambiguous branches, categories that overlap, and a structure that mirrors department ownership rather than user concepts. |
| Contextual navigation | People need a likely next step, a related item, or a route back while working within a particular task or record. | Links that appear only in one state, unclear relationship labels, and context links that become dead ends when opened directly. |
| Search | People know a term, identifier, name, or specific destination, or the corpus is too broad or cross-cutting to browse efficiently. | Unknown vocabulary, poor metadata, no visible scope, opaque ranking, or treating search as a repair for unclear structure. |

Use hierarchy for orientation and exploration, not as a requirement that every person traverse every level. Use contextual links for adjacency and task progression, not as the only route to essential content. Use search for direct retrieval and cross-cutting discovery; it cannot compensate for missing, stale, or inconsistently named content. As the corpus grows, consider facets, scopes, and indexed metadata only when they map to real user distinctions. There is no universal item-count threshold at which search or another navigation model becomes necessary. Compare task frequency, number and stability of destinations, term familiarity, metadata quality, permission boundaries, and the observed cost of browsing.

For example, a small set of stable application steps with prerequisite order can use a hierarchy or explicit sequence, while a knowledge base with overlapping topics may need both topic browsing and search. A staff member who knows a case number may prefer direct search; a first-time visitor who only knows they need to renew a permit may need task-oriented categories and plain-language entry points. These are hypotheses to validate, not fixed rules based on product type.

Search scope, query behavior, results, filters, and empty/error recovery belong in [search and filtering](../components/search-and-filtering.md). Avoid repeating those interaction specifications here.

## Provide alternate paths and orientation

People arrive from menus, internal links, external search, bookmarks, notifications, shared URLs, or a resumed task. Design important destinations to make sense when opened directly: provide a descriptive page title and heading, enough context to understand the destination, a visible current location or task state when useful, and a clear route to a related next step or broader context. Do not make the homepage the sole recovery route.

Offer more than one route when evidence shows different user strategies or when tasks cross-cut the main hierarchy. Keep labels and canonical destinations consistent across routes. A sitemap or index can help people who need an overview; contextual links can make related tasks discoverable; a breadcrumb can expose meaningful parent levels. Add each mechanism only when it reduces a real orientation problem, and keep repeated navigation consistent. W3C WAI's [navigation design guidance](https://www.w3.org/WAI/curricula/designer-modules/navigation-design/) discusses menus, breadcrumbs, sitemaps, and search as complementary strategies used by different people.

For conformance, WCAG 2.2 SC 2.4.5 Multiple Ways is **Level AA**: a web page must be locatable in more than one way within its set of pages, except when it is the result of or a step in a process. This exception applies to process pages such as search results or a transfer confirmation; it does not remove the need for clear orientation and recovery in the task flow. See W3C's informative [Understanding Multiple Ways](https://www.w3.org/WAI/WCAG22/Understanding/multiple-ways); verify conformance against the normative criterion and the product's target.

WCAG 2.2 SC 2.4.8 Location is **Level AAA** and asks for information about a person's location within a set of pages. W3C describes breadcrumbs, sitemaps, and other indicators as possible approaches. This criterion does not make breadcrumbs mandatory: choose an indicator that fits the content and task. The W3C [Understanding Location](https://www.w3.org/WAI/WCAG22/Understanding/location) page explicitly labels its explanation informative and non-normative; use the normative WCAG text and applicable conformance target when making a compliance claim. Regardless of target, avoid making a breadcrumb the only way to understand or leave a page.

When a route changes or content moves, preserve the user's way back where practical: retain meaningful query, filter, task, or return context when safe; make direct links resolve; and give a useful destination when a former URL is retired. Do not preserve sensitive or unauthorized state in a shareable URL. Keep current-page indication, page titles, headings, and navigation labels aligned so the destination is recognizable visually and with assistive technology. Repeated navigation should be consistently identified, operable using supported input methods, and bypassable where appropriate; WAI navigation design covers these considerations.

## Validate grouping, labels, and routes

Choose a method for the uncertainty you have. Methods answer different questions and are not interchangeable:

| Method | Use it to learn | Example and observable evidence | Limits |
| --- | --- | --- | --- |
| Open card sort | How participants group a defined set of content items and what labels they give groups. | Give residents cards for “check inspection status,” “pay a fee,” and “change an address.” Observe whether they group by life task, service name, or department, and record groupings and label language. | Does not prove that a proposed hierarchy is easy to navigate, or decide the final structure by vote. Abstract cards can omit important context. |
| Closed card sort | Whether a proposed set of categories makes sense for a known set of items. | Offer categories “Applications,” “Payments,” and “Account” and ask where “download a receipt” belongs. Observe placements, uncertainty, and split patterns across participants. | Tests the provided categories, not whether categories are complete or whether people can find an item in a real navigation. |
| Tree test | Whether a proposed text hierarchy and labels let participants find destinations without visual layout or search. | Ask “Where would you update your mailing address?” Observe first choice, final destination, backtracking, direct success, and confidence; compare patterns across tasks and relevant user groups. | Does not test page content, visual discoverability, contextual links, or whether users can operate the rendered navigation. A correct final answer after repeated backtracking still signals friction. |
| First-click test | Whether a page or prototype gives a plausible first action for a specific task. | Show a service landing page and ask “Find out if you need to renew this year.” Record the first clicked target, time to first click if useful, and whether that target matches the intended route. | A first click is not task completion. It depends on the exact screen, task wording, and prototype fidelity; it cannot alone validate the full structure. |

Use open sorting when the grouping model is uncertain; closed sorting when categories exist but item fit is uncertain; tree testing when the text hierarchy is the question; first-click testing when prominence, labels, or route choice on an actual screen is uncertain. For example, a tree test can show that “Services > Residents > Permits” supports a permit lookup, but cannot tell whether a visible “Check a permit” link is noticed on the home screen. A first-click test can answer that visibility question, but cannot show whether people can recover once inside a deep hierarchy. Use a combination only when each method addresses a distinct unresolved decision.

Define tasks in users' language without echoing the label being tested. Include common, high-impact, ambiguous, and edge tasks. Recruit people who resemble the affected audience, including different levels of familiarity and relevant access needs. Record successful destination, first choice, path length, backtracks, wrong turns, abandonments, confidence or hesitation, and participant vocabulary. Segment results when different audiences face different terminology or access. Treat these as diagnostic observations; set acceptance criteria before testing based on task risk and a baseline, not an invented universal percentage or click-count threshold. Follow up unexpected patterns with a question or another method, then revise and recheck the affected tasks.

Supplement direct research with analytics, internal search terms, support contacts, and observed task failures. These reveal where to investigate, but do not by themselves explain intent. The [Ministry of Justice site-structure guidance](https://websitebuilder.service.justice.gov.uk/designing-your-site/site-structure/) recommends using existing evidence and user research, testing grouping and labels, and observing people attempting realistic findability tasks.

## Search, filters, and sorting in the overall IA

Make search available when direct retrieval or cross-cutting discovery is part of the task model, and make its scope understandable. Search should lead to stable destinations that are also reachable through suitable browsing or contextual routes when those routes help. Use filters only when they express meaningful user distinctions in the content model; keep their vocabulary consistent with labels elsewhere. For control behavior, applied state, sorting, result feedback, and recovery, follow [search and filtering](../components/search-and-filtering.md).

## Cover states and change over time

Consider initial, loading, first-use empty, filtered empty, populated, sparse, overflow, partial failure, recoverable error, success, disabled, permission-denied, stale/conflict, and offline/degraded states where they can occur. For every relevant state, make clear what happened and what useful action comes next. A destination removed by policy or access change needs an understandable explanation and a safe alternative, not a link that appears valid but strands the person.

For long journeys, identify save/return behavior, identity/permission transitions, interruption points, duplicate submissions, confirmation, and whether the user can review before committing. Reduce redundant collection across steps by reusing known data safely, while allowing correction. For any information architecture that changes over time, name the owner for label and link maintenance, monitor broken or redirected destinations and recurring unsuccessful tasks, and define how stale content is reviewed, updated, merged, or retired. Recheck high-impact paths after structural changes and keep redirects aligned with current terminology; a redirect should take people to the closest valid destination, not simply a generic landing page.

For a cross-channel handoff, map what the person must repeat, what each channel can access, and where identity, consent, permissions, or service ownership change. Offer a clear status and resume path when technically supported; do not copy sensitive context across channels without authorization. A blueprint is worthwhile when a handoff or backstage dependency changes the design decision; for a simple single-channel task, a short flow can be sufficient. Validate with an interruption and channel switch, including expired links and denied access.

## Related

See component guidance for [search and filtering](../components/search-and-filtering.md) and [navigation and overlays](../components/navigation-and-overlays.md). Use [design a flow](../workflows/design-a-flow.md) for a repeatable flow design process.
