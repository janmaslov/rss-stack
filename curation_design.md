# FreshRSS categories and reading preferences

## Organizing subscriptions

Create and rename categories in FreshRSS Subscription management. A subscription belongs to one category. Under **Extensions → RSS Curation**, each subscription has its own **Retrieve full text** checkbox. New subscriptions use the native feed body by default. Moving a feed preserves its full-text setting. If a publication offers multiple subscribed feeds, each has a separate switch. [FreshRSS subscription management](https://freshrss.github.io/FreshRSS/en/users/04_Subscriptions.html)

**Reading rules** default to Apply for new categories. A category can choose Always include, and a feed can inherit or override either choice. For example, Game Informer can use its native text while Game Developer retrieves the full article. Both can inherit the Games category's reading rules. Personal blogs can always be included, with just Josh Comeau set to retrieve full text.

For these 20 subscriptions, keep the five subject folders. **Games** encompasses releases, development and the games business. **Technology** accommodates mixed feeds such as Wccftech, Hacker News and heise alongside hardware testing and industry commentary. **Web development** groups CSS-Tricks and Smashing Magazine. **Swiss news** groups the two local outlets. **Personal blogs** provides one place to set the shared Always include default. Daring Fireball stays in Technology to apply the same reading policy as other tech commentary. The folder name is for navigation. The classifier receives the publication, title and article text.

The workstation test submitted the actual settings forms and refreshed feeds in the same category. The source with native text retained its 141-character article. The JavaScript source expanded from a 26-character teaser to 1,053 characters. Both kept their retrieval settings after moving to another category. The test also changed the JavaScript feed's reading rules to Apply and verified that the classifier saw the expanded text. Crawl and classification failures preserved the teaser in FreshRSS and omitted it from the shared RSS feed.

The standard **Add feed** form imported 15 arslan.io articles immediately into an Always include category. For the initial bulk setup, importing an OPML file through the web interface with scheduled refreshes disabled created the subscription with zero articles. After enabling full-text retrieval, the first refresh expanded the fixture's summary to 1,053 characters. This lets the starter subscriptions use their chosen settings from the first batch.

### Publisher samples

On December 6, 2026, an isolated local account processed the first entry from each available publisher feed using the suggested per-publication settings. Nineteen feeds returned an entry. Nine entries used native RSS text, nine expanded successfully, and one Hacker News destination yielded no article. The 15 entries that qualified appeared in the shared RSS with the same article IDs and reading HTML as in FreshRSS, allowing for XML newline normalization. The three automatic exclusions and the failed extraction were absent.

The initial VideoCardz URL, `/feed`, returned HTTP 403. A subsequent refresh of its official `/rss-feed` URL imported 30 summaries in the preview, completing feed retrieval for all 20 publications. The preview uses native text and Always include for VideoCardz. The shared RSS returned the original summary HTML for each visible VideoCardz entry. [Publisher’s RSS guidance](https://videocardz.com/pixel/amd-deploys-war-room-to-monitor-our-website-for-leaks)

| Publication | Native text | Stored text | Decision for the sampled article |
| --- | ---: | ---: | --- |
| Game Informer | 8,197 characters | 8,197 characters | Excluded a weekend recommendations list |
| LTT Labs | 194 characters | 22,182 characters | Included operating-system tests |
| SRF | 111 characters | 4,100 characters | Included Swiss political reporting |
| CSS-Tricks | 333 characters | 5,270 characters | Included a typography article |
| Josh Comeau | 304 characters | 12,618 characters | Included under the personal blogs setting |

The failed Hacker News link led to a site whose JavaScript threw a WebGL initialization error in the stock crawler. Its article loaded in ordinary Chromium on the same machine. A longer crawler wait still yielded an empty page. FreshRSS retained the original comments link and held the item for review. Three further Hacker News destinations all returned readable text. The reading rules included two technical stories and excluded an unrelated science story. Extraction quality and availability can vary within one publication.

The 86,193-character heise sample was a seven-product shopping guide with a comparison, FAQ and individual tests. The reading rules excluded it. In a separate local test, the crawler retained all six main paragraphs of a German report on YouTube and all seven of a promotion for heise’s Mac & i magazine. Both reading copies omitted the newsletter and footer text checked against the publisher pages. The curated feed published the YouTube report and excluded the magazine promotion using the starter rules and standard extractor.

## Steering decisions

The unmodified LLM Classification extension has an editable **User prompt** field. The adapter accepts one plain-language rule per line. Any matching Keep rule makes an article eligible. Any matching Skip rule excludes it. The adapter sends the rules together to D3 Flash in one native decision request per article. Its diagnostics can log the rule choices and probabilities. A reader can use the prompt and manual labels without consulting scores. [Upstream extension](https://github.com/FreshRSS/Extensions/tree/b7185834c086fc558665aa4911b08992aa8cbb74/xExtension-LlmClassification)

The starting prompt applies across all classified subscriptions. It judges editorial quality by the information the article delivers. A purchase link, sponsor disclosure or mention of AI can appear in useful reporting. Keep at least one applicable Keep rule when editing the prompt. The last four lines supply the article and its publication to the adapter.

```text
Keep: The main subject is video games, the games business, technology, the tech industry, web development, or Swiss public or local affairs.
Skip: The main purpose is to sell or promote a product, workshop, subscription, or offer. Ignore advertising surrounding the article and keep independent tests with a sponsor disclosure.
Skip: The author selects preferred games, shows or products and recommends which ones the reader should play, watch or buy, such as a best-of ranking, weekend picks, or a gift guide.
Skip: The article mainly recycles a headline, sales claims, search phrases or interchangeable advice. It offers little concrete reporting, firsthand observation, useful explanation or specific evidence of its own.
Skip: The main attraction is watching a playthrough, a personal opinion column about playing a game, tips or trivia for players, or routine patch notes about cosmetics, balance, fixes or challenges. Game reviews and announcements of substantial new playable content are outside this rule.
--- Article ---
Feed: {feed_name}
Title: {title}
Article: {content}
```

On the workstation RTX 3090, the original four-rule prompt matched all 27 existing publisher examples, with a median adapter response of 0.855 seconds. A free-form paragraph followed by an overall publication decision matched 24 of 27. A second variant that considered interest and exclusions separately missed the same three lists. The examples and their expected labels were reused from the [earlier trial](model_trial.md). This measures agreement with those reference decisions. A shorter version of the rules also incorrectly excluded a fictional release announcement, so wording matters.

An earlier trial limited the gameplay rule to Game Informer. It matched the reader’s seven Game Informer decisions, including the two factual catalogs and the recovered StreetPass retrospective. Revising the list rule also admitted Siliconera’s catalog of games, release dates and demos announced at a showcase.

The five publisher-independent rules above reproduced the previous automatic decisions on 164 real articles and six synthetic controls. They matched eight of the reader’s nine explicit preferences, including the fan-made Zelda expansion. The single disagreement was the LiberNovo chair review, which describes firsthand assembly and testing. A candidate rule about impression-based purchase advice matched the chair and five real game reviews. The local account uses a manual Exclude for the chair. The published feed retained the Zelda story automatically. These examples test editorial usefulness and cannot establish whether a person or an LLM wrote a story.

The prompt retains the feed name as context. Changing only the source between Game Informer and Wccftech preserved eight of the nine example decisions. Omitting the feed name entirely excluded the chair on topic grounds and matched all nine, but it also dropped the Witchbrook development milestone, two SRF articles including new evidence in the Crans-Montana fire investigation, and the synthetic open-source debugger release.

An isolated FreshRSS account replayed a 22,182-character LTT Labs article. With the 4,000-character excerpt, both the original four-rule policy and a twelve-rule policy published it. With unlimited article text, llama.cpp reported that the 4,997-token input exceeded its physical batch size. The adapter returned HTTP 422 once, and FreshRSS retained the complete story with the failed-classification tag. Restoring the excerpt setting published the next copy while the earlier failure remained available for review.

### Choosing source feeds

On December 6 the Game Informer News feed still carried the Wolverine update and GTA meditation guide and omitted the Thief reveal filed under Previews. The full feed preserves announcements, features and retrospectives for classification. Of 50 entries, only StreetPass had images with no RSS text, including in the Features feed. The local reading copy was repaired from the public article, and the publication continues using native RSS. [Publisher’s feed directory](https://gameinformer.com/rss)

Wccftech’s Hardware, Gaming and Industry RSS feeds returned 20 entries each, covering 53 distinct article URLs between them. The main feed remains a single subscription covering all three interests. SRF already uses its Switzerland section, which returned 60 domestic stories, including the Basel cloud-outsourcing dispute. Local human-interest stories also appear in this section. [Wccftech Hardware](https://wccftech.com/topic/hardware/feed/) · [Gaming](https://wccftech.com/topic/games/feed/) · [Industry](https://wccftech.com/topic/industry/feed/) · [SRF Schweiz](https://www.srf.ch/news/bnf/rss/1890)

In the local preview, the current rules included all 20 Wccftech stories and 54 of 60 SRF stories. All 80 had expanded reading copies. SRF carried HTML for interactive widgets inside article metadata. A poll in the second accepted story caused the reader to hide everything after it. The extraction hook now drops markup-bearing widget attributes before handing the reading copy to FreshRSS. Repairing the 22 affected copies preserved their text, links, images, labels and read state. Chromium displayed all 60 entries, and the accepted article bodies matched the shared RSS.

## Publication and older stories

An acceptance test submitted the starting prompt through the upstream extension's settings form. It then added a single Skip rule about routine release announcements. New copies of a fictional release announcement, a studio payroll investigation, and a sponsored shopping offer exercised the change. Only the release announcement switched from included to excluded. This extra rule was a test case.

The original decisions and article IDs survived a feed refresh. This required the enrichment extension's hooks to save FreshRSS's original publisher hash before adding tags and restore it after the classifier hook runs. Without that step FreshRSS treated its own classifier tags as a publisher change. The corrected test issued zero new model calls on an unchanged refresh. A later publisher edit can trigger a future classification. Saving reading preferences does not start an archive-wide job.

FreshRSS's native **Include** and **Exclude** labels changed the shared RSS output end to end. Exclude took precedence when both were present. Removing both restored the automatic decision. Applying a label affects only that article. The reader can correct a story directly without a review queue or training step.

After importing 30 VideoCardz summaries, the default 20-entry shared feed contained only VideoCardz. Adding `&nb=100` to the link from the saved-query settings returned 30 VideoCardz, 43 Game Informer, 15 arslan.io and 12 CSS-Tricks entries. An anonymous conditional GET returned HTTP 304 for unchanged content. In a separate fixture account, a reader using the previous cache validators received HTTP 200 after each manual label change. An older story marked Include appeared in a wide window and kept its original place behind the newest story.

Newsboat 2.41 subscribed to that 100-item URL as an independent RSS client. Its cache matched the feed’s article IDs, publisher links and HTML for all 100 items, including expanded CSS-Tricks articles. A second refresh preserved the IDs. In a disposable fixture account, Newsboat fetched a newly included article and retained its downloaded copy of a subsequently excluded article. A fresh Newsboat subscription reflected both corrections.

## Container replacement

A separate workstation project used the Docker Compose client, the Podman backend, and the three stock images in the manifest. Workstation overrides selected the RTX 3090 via CDI and accommodated SELinux mounts. After a forced recreation, all three container IDs changed. The same FreshRSS login and private RSS URL worked, and the stored article IDs and HTML, editable prompt, category and feed settings, and both manual labels matched their pre-replacement values. A new LTT Labs article was then expanded, classified and published through the original URL.

This test also exercised a Smashing Magazine article that redirects to its canonical hostname. Crawl4AI returned the original HTTP 301 and the final HTTP 200 in separate fields. The enrichment extension now checks the final status when available. A revised feed entry recovered its article body through the normal refresh path.

In a separate run, the stock FreshRSS cron job fetched a newly subscribed test feed, expanded an LTT Labs article, classified it and published the full reading copy. The rehearsal used a one-minute schedule. Configuring a dedicated HTTPS origin generated both the private subscription URL and the RSS self link at its root `/api/query.php`. The request went to the workstation backend using a test hostname. Public DNS, TLS and the production proxy are handled separately by the operator.

FreshRSS's `latest` tag resolved to the previously tested 1.31.0 image. This rehearsal verifies same-version container replacement. Future FreshRSS database migrations need validation against the corresponding release.

## Xen deployment

On 6 December 2026, Compose Manager Plus started FreshRSS 1.31.0, Crawl4AI 0.9.6 and llama.cpp serving D3 Flash on Xen's RTX 3080. Before the first refresh, a native SQLite export from Xen matched every row of the local review database, including all 190 articles and eight manual label assignments. A browser-form login verified the saved reading prompt and the per-publication settings. Through the Xen backend, the saved query supplied a canonical HTTPS subscription URL and returned 100 RSS items.

A first refresh imported 50 LTT Labs articles, expanded all 50, and selected 49. The selected articles appeared in the subscription feed with the same HTML stored in FreshRSS. The built-in cron job checks for due subscriptions at minutes 7, 22, 37 and 52.

The first scheduled refresh completed on all 20 requested subscriptions and the default FreshRSS release feed. The database held 1,010 articles. All 100 published RSS items matched their stored reading copies and met the saved query's inclusion rules. Four article pages failed extraction (three Hacker News destinations and one 20 Minuten page). Four Smashing Magazine wallpaper articles exceeded the configured 2,048-token physical batch. All eight original entries were retained. The [model trial](model_trial.md#physical-batch-size-and-long-inputs) records the results of replaying the four classification failures with larger physical batches.

## Proposed custom feeds

An output such as **Curated** or **Important** is a saved view of stored articles. Each publication keeps its existing RSS refresh interval and full-text retrieval setting. An article version is fetched and, when enabled, expanded once. Multiple outputs can select that same entry. The FreshRSS entry ID, labels, read state and favourite state belong to the entry. Separate ordinary RSS subscriptions in NetNewsWire can each have their own read state.

### Reading and editing

Give each output a name and editable Keep and Skip rules in FreshRSS. A publication-specific rule can narrow one output's policy. Offer a shared place for genuinely universal exclusions, such as thin promotional articles. Keep subjects and editorial preferences with the output they concern. Important can select a consequential German political decision even if the topic falls outside Curated. Choose eligible sources using the existing categories and subscriptions. Preserve zero model calls for pass-through sources unless the reader explicitly selects them for a model-driven output.

Manual corrections use the existing FreshRSS labels. **Exclude** removes an entry from all outputs and wins if both labels are present. **Include** places it in Curated. Every specialist output still evaluates its own criteria. A manually included release calendar can therefore appear only in Curated. Prompt edits apply to new or revised entries. A proposed **Preview changes** action would compare saved and draft rules on a small sample of already-stored stories, showing which titles enter or leave. Opening the preview would only read stored text and run inference.

### Initial Important rules

Look for a concrete development, who is affected, and the likely scale or duration of the consequences. Cover world events, Swiss and German politics, consequential technology advances and setbacks, and risks to widely used software or infrastructure. A game studio opening or closure, a major strategic announcement, or a platform change affecting developers can qualify. Ordinary game reveals, routine patches, and cosmetic DLC belong under the ordinary reading rules. Qualifying decisions apply to each story independently. Quiet days can produce an empty feed.

A local four-story check exercised this distinction on archived reading copies. The proposed rules selected the Swiss health-insurance deductible proposal and Valve's Steam Next Fest cancellation. They skipped a local holiday feature and the routine GTA graphics and performance patch that the first importance question had selected. German politics, security reporting, beneficial technology developments and studio announcements still need separate held-out examples.

### Implementation and compatibility

Keep a stable internal identifier for each output across renames and preserve its private sharing token. FreshRSS handles the public feed and normal search. For readers subscribing to overlapping outputs in NetNewsWire, a further native saved query can select Curated minus Important using existing decisions. A read-only check on the local preview used two overlapping example entries. The native search returned exactly the other 170 of 172 Curated entries.

The deployed upstream classifier accepts multiple tags but owns a single user prompt and allowed-tag list. The local comparison below also considers a small fork of the classifier extension. Prefer a single owner of editable rules. Test that a failure unique to Important leaves an otherwise valid Curated decision publishable. Verify the existing Curated link, historical decisions, user labels, all four publication modes, and one retrieval per revised article before migrating.

### Classifier and FreshRSS upgrade rehearsal

Three disposable implementations ran the same fixture suite on the installed FreshRSS 1.31.0 image and the published edge image at `b39b5ed39d`. That edge revision was 55 commits ahead of the release, including changes in feed refresh, entry and saved-query code. The suite checked actual published RSS with a deterministic model and crawler. The four-story language check above used the real workstation model. [FreshRSS changes between the two revisions](https://github.com/FreshRSS/FreshRSS/compare/09f4b078c8b93117f284072f345d56379250f51e...b39b5ed39dccd1ba0656aa334a3e898d136a9e2d)

| Approach | What the trial exercised | Ongoing maintenance |
| --- | --- | --- |
| Unmodified classifier and adapter | One upstream prompt containing both sets of rules, multiple decision tags on one entry | Keeps upstream's transport, retries and revision handling. Separate editors would need a durable way to represent their rules in that one prompt and align the allowed tags. |
| Small fork of LLM Classification and adapter | A second independently stored rule in the classifier's settings, editable in its existing form, using the existing classification hook | Reuses upstream's transport, retries and revision handling. The local patch is confined to classifier settings, its form and prompt assembly. Track upstream changes in those areas. |
| Native D3 in RSS Curation | The curation extension owned both sets of settings and called the decision endpoint directly, with the chat bridge and LLM Classification absent | Removes the compatibility endpoint. RSS Curation would take ownership of transient retries, prompt fingerprints on revisions and migration of existing classifier settings. Full parity in those areas would still need testing. |

All six runs passed. A fixture article appeared only in Important, another appeared in both outputs with the same ID and body, and a specialist-only HTTP 503 left an ordinary article publishable in Curated. The tests also covered one crawl for a two-output expanded story, unchanged refresh, failed revision, preserved reading copy, global Exclude and Curated-only manual Include.

A second trial replaced the stable container with edge over the same populated data volume and fork. The fingerprint of eight stored entries, nine subscriptions, tag definitions, three manual label assignments, rules, saved query definitions and both RSS memberships and bodies matched before and after. A new article was classified and published through both original URLs after replacement. The trial patch applied cleanly against classifier snapshots from September, October and November 2026 and current main. Clean application checks text compatibility; the runtime checks used the deployed classifier revision. [Upstream classifier history](https://github.com/FreshRSS/Extensions/commits/main/xExtension-LlmClassification)

**Recommendation.** Prototype the independent editors in a small fork of LLM Classification. Keep extraction in RSS Curation and the D3-specific choices in the adapter. Represent custom outputs by stable IDs, derive the allowed output tags from their definitions, and keep upstream's existing prompt valid when upgrading a single-output account. The trial used a fixed second editor and an explicit allowed-tag list. Add, rename, disable, preview, and import of real existing account settings are the next prototype checks. Keep the shared-feed and populated-volume upgrade tests runnable against candidate images as the design moves into implementation.

## Using the classifier fork

In **Extensions → LLM Classification → Custom feeds**, the new-feed form starts with **Important** and editable reading rules. Use **Preview changes** to compare the saved and draft rules on up to five recent eligible articles. Each row shows the two decisions, including an unavailable result if inference failed. The preview reads the stored article body. **Save feed** creates the native FreshRSS query and enables the private RSS link in **Settings → User queries**. The first matching new or revised article appears at its usual publication position. Additional feeds use the same editor. The original Curated prompt remains in the upstream settings form.

With no sources selected, Important evaluates subscriptions that already apply reading rules. Select categories or individual subscriptions to narrow it. To include an “Always include” publication such as VideoCardz, select a source and enable the pass-through checkbox. Each eligible custom feed adds one adapter request per changed input. The adapter asks D3 all applicable Keep and Skip questions for that output together. Both feeds publish the same FreshRSS entry ID and reading copy. Shared exclusions apply to model-driven outputs. The existing manual Include and Exclude labels keep their precedence.

Rename keeps the subscription URL. Disabling pauses classification and RSS sharing, and re-enabling restores the link. Deleting a disabled feed removes its saved query and leaves articles and manual labels intact. If a reader already downloaded an item it may keep its own copy. Saving changes starts no archive job.

### Maintaining the fork

The classifier is assembled locally from a pinned FreshRSS/Extensions commit. The integration patch changes two upstream files. It attaches a second entry hook, dispatches custom-feed form submissions, lets both classifiers use the same upstream article formatter and includes the custom editor below the upstream form. All custom settings, classification and markup live in three additive files. The build uses the original extension name, metadata and license. The transport, retries, request cache and Curated revision handling come from upstream. The new hook depends on the signatures of upstream methods for formatting prompts, sending requests and retrieving the previous entry. Those methods are private to the classifier, so changes to them need a runtime compatibility test even when the patch applies. [Integration patch](classifier-fork/integration.patch) · [Fork sources](classifier-fork/additions) · [Build and update instructions](README.md#update-the-classifier-fork)

The completed fork passed the populated-account and HTTP form suite on FreshRSS 1.31.0 and the edge image at `b39b5ed39d`. Both runs began with the stock classifier and exercised authenticated form submission, shared RSS, manual precedence, one crawl for overlapping outputs, independent model failures, prompt edits, source selection and preview. An unrelated native query kept its original numeric ID through creation and deletion of custom feeds. Rotating a custom feed’s token in native FreshRSS settings and then editing its rules kept the new subscription working and the old URL revoked. [Repeatable suite](tests/check-freshrss.sh)

Six additional fictional news examples went through the workstation’s real D3 model with the prefilled Important rules. It selected a German national rail funding law, coordinated fixes for widely used browsers, a widely deployed emergency-alert technology and a game studio closure. It skipped a routine game reveal and a village winter market. These examples check the intended distinctions; editorial precision across live publications still depends on the mix of stories.

The same overlay also built against Extensions commit `4b8fa091`, whose classifier tree matched the pin, and the older October commit `8ad3b24a`, whose classifier implementation differed. All 12 runtime checks passed with the October base on FreshRSS 1.31.0. A deliberately conflicting patch stopped the build without changing the existing package.

The repository fixes LF line endings for the fork and its shell test runner. This allows a working tree with Git’s automatic CRLF conversion enabled to build against the same upstream blobs.

### Populated account rehearsal

Two copied workstation accounts went from stock LLM Classification 0.3.2 on FreshRSS 1.31.0, to the fork on 1.31.0, to the fork on edge over the same data directory. The larger account paired its real local settings and prompt with the archived 190-entry review database. Its 21 subscriptions, eight manual label assignments and all 172 items returned by the original Curated URL matched the baseline. The second account retained its original four entries and its ordinary feed. Both accounts still accepted their existing logins.

Creating Important through the authenticated form on stable started an empty feed. Its sharing token and rules survived the switch to edge. Previewing five archived articles through the actual workstation D3 model selected two and skipped three. A separate import with controlled decisions published two new articles to Curated and one of those to Important. Applying Exclude removed that article from both feeds, and clearing the label restored it. These checks used loopback HTTP and disabled the scheduled publisher refresh.
