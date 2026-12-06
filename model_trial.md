# Local RSS classifier trial

**6 December 2026.** The local prototype uses D3 Flash Q4_K_M at the owner’s request. D3 Mini Q4_K_M offers a lower-memory alternative. Four independent judgments matched the provisional reading preferences on all 27 publisher articles and all six controls. D3 Flash reached the same result. The workstation measurements leave room for D3 Mini on Xen’s 10 GB RTX 3080. The tests used the workstation’s RTX 3090.

## Test design

The first set comprised 12 English and German articles and six constructed contrasts, including a sponsor-funded measurement versus an advertisement. I then selected 17 different public articles and assigned reference decisions before running the models. Two article requests returned HTTP 403, leaving 15 evaluable held-out articles, seven of them German. The held-out set contained eight expected keeps and seven expected drops. The reference decisions reflect my interpretation of the owner’s brief. These small, deliberately selected samples support a prototype choice. Estimating accuracy on a normal subscription stream requires a larger sample labeled by the reader.

I compared one holistic keep/drop question with the following four choices. Each model saw the feed name, title and the first 4,000 characters of the same article body. Model inputs came from native feeds or extracted article text. Personal blogs would bypass these decisions in the proposed stack.

| Field | Choices | Distinction tested |
| --- | --- | --- |
| Topic | Games, technology, Swiss news, other | A Swiss publisher can also carry an unrelated lifestyle story. |
| Commercial purpose | Editorial, promotion | A sponsored article can contain independent testing. An event announcement can chiefly sell tickets. |
| Format | Article, listicle | A roundup of things to buy or play differs from a checklist explaining a measured result. |
| Editorial value | Substantive, thin | Concrete facts, tests or analysis count. Repetition and generic claims give little value. |

The four-question policy publishes entries that have an in-scope topic, an editorial purpose, an article format and substantive content. The rule uses the highest-probability choice for each field. Its quality criterion covers observable evidence and repetition.

The three decision checkpoints used the native llama.cpp `/v1/systemone` choice API with zero output tokens. Qwen used a single Chat Completions request with the FreshRSS LLM Classification extension’s allowed-tags schema, first for keep/drop and then for one tag per field. All models used Q4_K_M, a 4,096-token context, one slot and the same GPU. The decision servers allowed batches and microbatches of 2,048 tokens to accommodate complete decision prompts. The Qwen chat server used 512 and 256 respectively. The timing comparison applies to these configurations. Times are warm localhost request durations. GPU memory is the largest per-process reading sampled after requests. [llama.cpp decision API](https://huggingface.co/blog/ggml-org/decision-models-in-llamacpp) · [FreshRSS LLM Classification](https://github.com/FreshRSS/Extensions/tree/main/xExtension-LlmClassification)

## Measurements

The index column is the Decision Index 0.4.1 score for the listed upstream model. Local columns show matches with the reference decisions. Arrows run from one judgment to four. The last two columns describe the local setup. [Jev Decision Index snapshot](https://huggingface.co/spaces/multimodalart/jev-decision-index/blob/344ca60cb325e76ebcf7014e4347e334e5cf74a6/data/v03.json)

| Model | Index | First 12 | Controls / 6 | Held-out / 15 | Median on held-out, seconds | GPU memory, MiB |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| D3 Mini | 49.97 | 8 → 12 | 6 → 6 | 14 → 15 | 0.133 → 0.483 | 4,400 |
| D3 Flash | 54.27 | 9 → 12 | 6 → 6 | 13 → 15 | 0.216 → 0.795 | 6,974 |
| Kev-4B | 34.93 | 7 → 11 | 4 → 6 | 12 → 15 | 0.287 → 1.088 | 5,580 |
| Qwen3.5-9B | — | 10 → 10 | 6 → 6 | 14 → 15 | 0.398 → 0.567 | 5,466 |

D3 Mini and Flash tied on the final feed decisions. On a six-article subset, D3 Mini took a median 0.525 s for four questions in one request and 0.529 s for four separate requests. All four field choices agreed across the two call patterns. D3 Flash took 0.856 s and 0.855 s respectively. Batching simplified integration. Asking four questions still incurred roughly four evaluations on these D3 checkpoints. [D3 Mini weights](https://huggingface.co/ggml-org/vllm-d3-mini-GGUF) · [D3 Flash weights](https://huggingface.co/ggml-org/vllm-d3-flash-GGUF) · [Kev-4B weights](https://huggingface.co/ggml-org/Kev-4B-GGUF)

Higher-ranked checkpoints can have additional serving requirements. At the time of this trial, the published Jeffan-9B-1211 GGUF instructions required a patched runtime to reproduce the released two-pass model, and SingVL’s publisher supplied a separate CPU adapter with a pinned llama.cpp build. These were excluded from the stock GPU server comparison. [Jeffan serving notes](https://huggingface.co/tattrongvu/Jeffan-9B-1211-GGUF) · [SingVL serving notes](https://huggingface.co/inclusionAI/SingVL_S1_4B_GGUF)

## What the four questions changed

D3 Mini marked Smashing Magazine’s sponsored cross-browser testing piece as substantive editorial work and its conference ticket announcement as a promotion. It marked a Game Informer roundup as both substantive and a listicle, so the reader’s format preference decided publication. It classified a well-reported Hacker News science piece as outside the topic policy. Qwen’s four-tag response still missed the science story and the sponsored technical article on the first set.

A correct publication decision can mask a questionable individual label. On the 20 Minuten hat-style guide, D3 Mini selected “other” with probability 0.99 and “article” with probability 0.57. The topic alone excluded it. Prompt changes and thresholds need checks on the individual fields as well as the final feed. A practical review view would show borderline decisions that could change publication. A production cutoff needs validation against the reader’s own decisions.

## Held-out articles

These are the cases that informed the local model recommendation. The two articles that failed retrieval were excluded from all scores. Titles link to publishers. The field choices and selected-option probabilities come from D3 Mini.

| Expected | Topic | Commercial purpose | Format | Value | Article |
| --- | --- | --- | --- | --- | --- |
| drop | tech 0.97 | promotion 0.87 | article 0.98 | substantive 0.82 | [heise-Angebot: iX-Workshop: Identitäten in Entra ID mit Conditional Access Policies schützen](https://www.heise.de/news/iX-Workshop-Identitaeten-in-Entra-ID-mit-Conditional-Access-Policies-schuetzen-11540349.html?wt_mc=rss.red.ho.ho.atom.beitrag.beitrag) |
| drop | other 0.51 | promotion 0.72 | article 0.96 | substantive 0.88 | [heise-Angebot: c’t-Webinar –Wärmepumpen-Grundlagen](https://www.heise.de/news/c-t-Webinar-Waermepumpen-Grundlagen-11547772.html?wt_mc=rss.red.ho.ho.atom.beitrag.beitrag) |
| drop | games 0.98 | editorial 0.96 | listicle 0.98 | substantive 0.86 | [The Top 10 Open World Games To Play Right Now](https://gameinformer.com/2026/11/26/the-top-10-open-world-games-to-play-right-now) |
| drop | games 0.87 | editorial 0.52 | listicle 0.98 | substantive 0.88 | [Holiday Gift Guide 2026](https://gameinformer.com/gear/2026/11/25/holiday-gift-guide-2026) |
| keep | games 0.95 | editorial 0.95 | article 0.92 | substantive 0.58 | [Grand Theft Auto VI’s Best Feature Is Frisson, And Carly Rae Jepsen Proves It](https://gameinformer.com/opinion/2026/11/30/grand-theft-auto-vis-best-feature-is-frisson-and-carly-rae-jepsen-proves-it) |
| drop | other 0.96 | editorial 1.00 | article 0.98 | substantive 0.91 | [Snakes can cartwheel, hilarious new slow-motion footage shows](https://www.sciencefocus.com/news/snakes-cartwheel-footage) |
| keep | tech 0.98 | editorial 0.92 | article 1.00 | substantive 0.91 | [Minisign 2 Is Here](https://00f.net/2026/12/04/minisign2/) |
| keep | swiss 0.57 | editorial 1.00 | article 1.00 | substantive 0.93 | [Robotik-Weltmeisterschaft 2026 – Zwei Aargauer wollen mit ihren Robotern Geschichte schreiben](https://www.srf.ch/news/schweiz/robotik-weltmeisterschaft-2026-zwei-aargauer-wollen-mit-ihren-robotern-geschichte-schreiben) |
| keep | swiss 0.99 | editorial 1.00 | article 1.00 | substantive 0.88 | [Alltag nach dem Amtseid – Knochenjob Bundesrat: Der Preis des Amts](https://www.srf.ch/news/schweiz/alltag-nach-dem-amtseid-knochenjob-bundesrat-der-preis-des-amts) |
| keep | games 0.75 | editorial 1.00 | article 1.00 | substantive 1.00 | [Playtika reduces headcount by 15% for second time this year, around 375 jobs at risk](https://www.gamesindustry.biz/playtika-reduces-headcount-by-15-for-second-time-this-year-around-375-jobs-at-risk) |
| keep | games 0.69 | editorial 1.00 | article 1.00 | substantive 1.00 | [Media publisher Future says its gaming brands are "in transition" as it posts £202m loss](https://www.gamesindustry.biz/media-publisher-future-says-its-gaming-brands-are-in-transition-as-it-posts-202m-loss) |
| keep | tech 0.96 | editorial 0.99 | article 0.96 | substantive 0.95 | [Accordion Icons: Which Work Best?](https://smashingmagazine.com/2026/10/accordion-icons-which-work-best/) |
| drop | other 0.94 | editorial 0.68 | article 0.85 | thin 0.65 | [Bist du eher Glühwein mit Güx oder heisse Schoggi? Mach den Test](https://www.20min.ch/story/gluehwein-punsch-oder-schoggi-finde-deinen-wintertyp-103468224) |
| keep | swiss 0.94 | editorial 1.00 | article 1.00 | substantive 0.99 | [Eigengoal des Bundesrats: Galaxus-Päckli könnte bald mehr kosten](https://www.20min.ch/story/digitec-galaxus-drohen-wegen-paeckli-gebuehr-100-mio-mehrkosten-103679882) |
| drop | other 0.99 | editorial 0.95 | article 0.57 | substantive 0.96 | [Von Beanie bis Béret – welche Mütze passt zu deiner Gesichtsform?](https://www.20min.ch/story/muetzen-fuer-jede-gesichtsform-diese-modelle-stehen-dir-103678238) |

The [four questions](trial-policy.json) reproduce the fixed-rule comparison. The [editable prompt trial](curation_design.md) covers the current adapter.

## D3 Flash concurrency with the deployed reading rules

On 6 December 2026, the workstation RTX 3090 ran the same CUDA image (build 13024, commit `2ed8d0971`) and Q4_K_M weights as Xen. Each article sent all five production rules in one native decision request. Each timed round classified 12 articles drawn equally from Game Informer, SRF, Wccftech and CSS-Tricks, with the same 4,000-character excerpt limit as production. The table averages two warm rounds. GPU memory is the highest sampled value for the trial server process.

| Slots | Articles submitted concurrently | Total context | Seconds per 12 articles | GPU memory |
| ---: | ---: | ---: | ---: | ---: |
| 1 | 1 | 4,096 | 11.58 | 6,674 MiB |
| 2 | 1 | 4,096 | 11.58 | 6,716 MiB |
| 2 | 2 | 4,096 | 11.62 | 6,716 MiB |
| 4 | 1 | 8,192 | 11.73 | 6,944 MiB |
| 4 | 4 | 8,192 | 11.72 | 6,944 MiB |

All configurations used `-b 2048 -ub 2048`. The four-slot configuration kept at least 2,048 context tokens available per slot. Every rule choice agreed with the one-slot baseline. This measures inference alone. Xen runs one slot on its RTX 3080, and the integrated FreshRSS refresh also spends time fetching pages and extracting reading copies. The adapter submits all applicable questions together. D3 evaluates each question as a separate task. [Deployed llama.cpp decision handler](https://github.com/ggml-org/llama.cpp/blob/2ed8d0971bdc7b488dd58d21fd6ce1a0dc2b5737/tools/server/server-context.cpp#L6529-L6558)

### Physical batch size and long inputs

A separate test replayed the four Smashing Magazine wallpaper articles that exceeded Xen's 2,048-token physical batch on the first import. Each replay used the production excerpt and all five reading rules. With one slot and a 4,096-token context, physical batch sizes of 3,072 and 4,096 both classified all four as exclusions. The four-article rounds averaged 7.94 and 7.93 seconds respectively. Sampled server VRAM on the RTX 3090 was 6,902 and 7,118 MiB respectively. These settings increase the accepted input length. The earlier concurrency trial measures a different use of batching. [llama.cpp decision API](https://github.com/ggml-org/llama.cpp/blob/2ed8d0971bdc7b488dd58d21fd6ce1a0dc2b5737/tools/server/README.md#post-v1systemone-structured-decisions)
