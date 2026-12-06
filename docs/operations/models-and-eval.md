# Models and eval

Every model call goes through the provider factory; the providers and their models are database records. A fresh install seeds one local Ollama provider with `nomic-embed-text` (embeddings) and `qwen3:4b` (extraction and query), taken from `OLLAMA_EMBEDDING_MODEL` and `OLLAMA_CHAT_MODEL` in `.env` (`config/ithildin.php`).

## Pull the models

```sh
make models
```

`make models` asks the app for the model names of every enabled provider on the `ollama` driver (`php artisan ithildin:ollama-models`, one name per line, each name once) and runs `ollama pull` for each inside the `ollama` container. The models land in the `ollama_data` volume, so a pull survives restarts and rebuilds. Run it again after adding a model to an Ollama provider in the admin; models already present are only checked. It fails when no enabled Ollama provider offers a model or when a pull fails. Disabled providers and other drivers (`openai_compatible`, `anthropic`) are left out.

`docker compose exec ollama ollama list` shows what is pulled. `make gpu` checks that Ollama sees the GPU.

## Answer time and timeouts

Ollama keeps a model loaded for `OLLAMA_KEEP_ALIVE` (default `30m` in `compose.yaml`; Ollama's own default is 5 minutes). The first question after that loads the embeddings and query models onto the GPU again, which can take tens of seconds; `docker compose exec ollama ollama ps` shows what is loaded. The app waits up to `OLLAMA_TIMEOUT` seconds (default 120) for a model and then shows "Could not answer". A question makes two model calls (embeddings and chat), so web requests may run for 300 seconds (`php_ini max_execution_time` in `docker/app/Caddyfile`); keep that above twice `OLLAMA_TIMEOUT`, or PHP stops the request with a fatal error before the app can show "Could not answer"; commands and queue workers have no PHP time limit.

## Model settings screen

Global admins open Admin > Model providers (`/admin/models`; the providers page is linked from its actions). It has one tab for the defaults and one per realm, and below them the last 50 model calls (when, realm, role, provider, model, duration, failures marked).

**Add a provider.** Open "Model providers" > "Add provider", give it a driver, base URL, data location and key, add its models with their capabilities (tool calling, structured output, embeddings), press Test, then Enable. A new provider starts disabled; its models only appear in the settings once it is enabled.

**Settings per role and realm.** Each role has a card with a select: embeddings needs a model with embeddings, query needs tool calling, extraction needs structured output. A realm tab starts with "Use defaults"; choosing a model there overrides the default for that realm only. A model without the capability, or an external model for a local-only realm, is refused with a message. Each card ends with "Leaves this machine", saying which data goes to which provider and region; OpenRouter also says that each request is forwarded to an upstream host whose data policy applies.

**Local-only realms.** The toggle on a realm tab restricts it to models that run on this machine. It is refused while a role of the realm uses or inherits an external model; change those first.

**Switch the embeddings model.** Choosing another embeddings model for a realm (or a new default, which moves every realm that follows it) starts an embedding switch: a queued job re-embeds all notes of the realm with the new model while search keeps using the old one. The embeddings card shows the progress (embedded of total). A failed switch shows its error and a Retry button that embeds only the notes still missing; the realm moves to the new model only when every note is embedded.

**Tokens per second.** The Ollama card shows the base URL and "Measure tokens per second", which times a fixed prompt on the default query model (only for a local Ollama model) and shows the last result.

## Rebuild the note graph

```sh
make rebuild-notes
make rebuild-notes REALM=3
```

Notes in PostgreSQL are the source of truth. `make rebuild-notes` (`ithildin:rebuild-notes`) embeds every note again with its realm's current embeddings model, rewrites the `Note` and `NoteChunk` nodes, and only then prunes the nodes PostgreSQL no longer backs (ADR-008), so the graph is never empty halfway. `REALM=<id>` limits it to one realm; an unknown realm fails before anything changes. A note that fails to embed is marked failed and keeps its old nodes; the command continues and exits non-zero at the end.

## Rebuild the ontology graph

```bash
make rebuild-graph
make rebuild-graph REALM=3
```

The graph is rebuildable from its sources. `make rebuild-graph` (`ithildin:rebuild-graph`) deletes the ontology nodes and edges of the realm (never `Note` or `NoteChunk` nodes, nothing of other realms) and replays the stored note facts of manual entries and the approved, not undone import rows with their decisions through the graph write path, in creation order. All writes are built before anything is deleted, so a broken source stops the run with the graph untouched. The command prints the facts and import rows replayed per realm; an unknown realm fails.

## Extraction queue worker

Extraction runs on its own worker, the `queue-extraction` service in `compose.yaml` (`php artisan queue:work redis-extraction --queue=extraction --timeout=270 --tries=3`), apart from the `queue` worker that handles embeddings and everything else (ADR-016). A model call can outlast the default worker timeout, so extraction has a dedicated Redis connection whose `retry_after` is above the job timeout. The job timeout comes from `ithildin.extraction.timeout` (default `2 x OLLAMA_TIMEOUT + 30`); keep the worker `--timeout` equal to it, and raise both when you raise `OLLAMA_TIMEOUT`. `make up` starts the worker and `make restart` restarts it; `make logs S=queue-extraction` shows its output. Without a running worker, queued extractions simply wait.

## Re-extract a realm

```sh
make reextract REALM=3
```

`make reextract` (`ithildin:reextract`) queues a new extraction for every capture and import note of the realm that is not withdrawn, and prints how many were queued and how many failed to queue (the command then exits non-zero); an unknown realm fails. The `queue-extraction` worker processes them one by one. When a new extraction produces the same output as the last reviewed one, the earlier decisions are copied and the extraction is marked reviewed without a graph write; otherwise it waits on the review list and the existing facts stay in place until you approve it. The review list and the Word batch page show how many extractions were approved without edits and how many duplicates there were, so a prompt or model change can be judged before reviewing.

## Change the embedding model

```sh
make reembed MODEL=nomic-embed-text
make reembed MODEL=7
```

Vectors from different embedding models cannot be compared, so search only uses chunks of the realm's current embeddings model. After pointing a realm at another embeddings model in the admin, run `make reembed MODEL=<name or id>` (`ithildin:reembed`) with the provider model's name or numeric id: it re-embeds the notes of every realm whose embeddings client resolves to that model and skips the others. Failing notes are marked failed and the command exits non-zero. Until it has run, the notes of those realms are not searchable. Pull a new Ollama model with `make models` first. Then run `make embed-entities` for those realms too (see below), or entity names only get cosine candidates again after the next graph write.

## Embed entity names

```sh
make embed-entities
make embed-entities REALM=3
```

Candidate lookup before extraction compares the note with the names and aliases of the realm's entity nodes by exact cosine similarity (ADR-019), next to the fulltext index. Each entity node carries `name_embedding`, `name_embedding_model_id` and `name_embedding_text` (its name and aliases, comma separated). After every graph write, including a rebuild, the `EmbedEntityNames` job on the default `queue` worker embeds the nodes of the realm whose text or embeddings model changed. `make embed-entities` (`ithildin:embed-entities`) does the same at once for one realm or every realm and prints how many names it embedded per realm; run it once after upgrading to this version and after changing a realm's embeddings model. A realm without an embeddings model is skipped; a failing realm is reported and the command exits non-zero after the others.

## Run the eval

```sh
make eval
make eval BASELINE=1
make eval RAG=1
```

The eval set lives in `evals/`: `fixtures/notes.json` (41 fixture notes with fixed ids) and `questions.json` (30 questions over the briefing's eight question types, each with an expected answer and the fixture notes that hold it). It is the yardstick for every change to prompts, models, ontology or retrieval.

`make eval` (`ithildin:eval`) runs as the first global admin (create one with `make create-admin`). It:

1. loads the fixture into the realm "Eval" (created if missing, the admin becomes realm admin) and inserts only the notes that are not there yet;
2. embeds the fixture notes that have no embedding for the realm's current embeddings model;
3. asks every question through the agent, the same path as the Ask screen, and stores the run with its answers; `RAG=1` (`--rag`) asks through the plain RAG answerer instead and marks the run `rag`;
4. prints the run id, k, the minimum similarity, the embeddings and query models, and recall@k per question type.

In agent mode each answer stores its tool log (tool names, arguments, how many nodes, edges and notes each call returned, and its error), whether the agent or the fallback pipeline answered and, for the fallback, why (`no_tool_calling`, `step_limit`, `malformed`, `model_failed`). The retrieved notes of an agent answer are the notes its `search_notes` calls returned, so recall@k means the same as in RAG mode; an answer that never searched the notes has none. A high fallback rate means the query model is unreliable at tool calling; `make artisan ithildin:eval-report {run}` shows it per type.

Recall@k is the share of a question's expected notes among the first k retrieved notes, averaged per type; questions that expect no notes (discovery) count as `n/a`. The models must be pulled, and a run with a local 4B model takes several minutes.

A question the model could not answer is stored with its error; the run is kept and the command exits non-zero. A fixture note that could not be embedded also makes the command exit non-zero, because it cannot be retrieved and lowers recall. Any other error while asking (for example Neo4j going away) removes the unfinished run. A fixture note id that already exists in another realm (say after renaming the realm "Eval") stops the load before anything is inserted, and so does a note in the realm "Eval" that is not in the fixture (notes are immutable, so after removing a note from the fixture, rename the realm to start a fresh one). A missing or incapable embeddings or query model stops the run with one error line before anything is embedded. The first finished run without errors or unembedded fixture notes becomes its baseline; `BASELINE=1` makes the new run the baseline instead, errors or not, and unflags the previous one.

## Extraction eval set

`docs/eval/` holds a second, small set for the Fuzzy recall and Temporal question types that measure extraction plus retrieval: `extraction-notes.json` (fixture notes with fixed ids) and `extraction-questions.json` (questions with the expected notes and the facts that extraction must put in the graph). `EvalFixtureLoader::extract()` inserts these notes into the realm "Eval", runs each through the `Extractor` with the realm's extraction model and approves every proposal in that realm only; it checks the extraction model first and skips notes whose extraction is reviewed, so a second run changes nothing, while a note whose extraction failed is extracted again. `extract()` first links the owner's membership to their person "Me" (entered when the realm has none) so that "I", "dad" and "my sister" resolve, then links every proposed node that has a suggested match to that node before approving the rest. The notes 105 to 108 and the questions x5 to x8 (Path and Temporal) depend on that resolution and on closing the old home when the owner moves; the graph fixtures hold the father Jan (`PARENT_OF` Me). `make artisan ithildin:eval-report {run}` prints `extraction duplicates N` (nodes of the realm's reviewed extractions that duplicated an existing name when the run finished) and, next to the baseline, the change. The set is not yet part of `make eval`; the wiring into the run follows in a later change.

## Import mapping suggestions

An upload of a CSV or Excel file first looks for a saved preset whose mapped headers are all in the file; the most mapped headers win, then the newest. A recognised preset is applied without a model call and the page says "Recognised as preset".

Otherwise the batch gets one suggestion, queued on the `extraction` queue (so the `queue-extraction` worker runs it). It is sent to the realm's extraction model, so it uses the same provider and local-only rule as extraction. What is sent: the headers, the first 10 rows with every cell cut to 200 characters, the ontology's labels, properties and relationship types, the external id sources, and graph candidates: your linked person, at most 20 of your realm's collections and the existing nodes whose names, aliases or external ids match sample values. Only nodes you may see are candidates. Nothing else of the file is sent; the batch page states whether the data leaves the machine for the realm's extraction model.

The reply is checked against the ontology. Invalid parts are dropped with a reason shown on the page and the rest is kept; a reply that is malformed twice ends with "No suggestion could be made" and an empty form. A model that is missing, refuses, times out or fails over HTTP ends the suggestion with its reason. The suggestion pre-fills the mapping form; nothing is written until you save the mapping and review the rows as usual. Every model call is logged in `model_calls` with role extraction.

"Suggest again" on the batch page replaces the stored suggestion. It is available to members who may write in the realm, only while the batch is uploaded, in review or failed. To keep the data local, use a local model for the extraction role or a local-only realm; a local-only realm never sends a suggestion to an external provider.

## Document import chunk size

`WORD_IMPORT_MAX_CHARS` (`ithildin.word_import.max_chars`, default 2000) is the longest chunk a Word document or a PDF page is split into. A chunk is recognised by the file's content and its position, not by its text, so after changing it a document imported earlier is still seen as imported up to its old number of chunks: undo the old `word` batch first, then import the document again.

## Judge and compare runs

```sh
make artisan ithildin:eval-judge 4
make artisan ithildin:eval-report 4
make artisan ithildin:eval-report 4 2
```

`ithildin:eval-judge {run}` walks the unjudged answers of a run: it shows the question, the expected answer, the given answer and its cited notes, and asks correct, partially correct or wrong. Every judgement is stored at once, so an interrupted session can be resumed by running the command again.

`ithildin:eval-report {run} [other]` prints both runs' headers and, per question type, recall@k and the counts correct / partial / wrong side by side. It also prints, per question type, how many answers used a graph tool, `search_notes` and the fallback ("graph / search / fallback"; a RAG run shows `rag`), and per question who answered and which tools ran. Without `other` it compares the run with the realm's baseline. Change one thing at a time (prompt, model, k, minimum similarity), run `make eval`, judge, and compare with the baseline.

## Recorded enrichment

The graph fixtures also enrich the Eval realm's works, without any network. `evals/fixtures/enrichment/` holds recorded source answers written by hand from the documented formats (not captured from the live APIs): `discogs/release-{id}.json` for the six releases of `discogs.csv` (labels Warp, Ninja Tune and Blue Note) and `tmdb/{movie|tv}-{id}.json` for the eight films of q07 and the shared-taste questions, whose `tmdb:movie/{id}` ids sit on the fact ends in `evals/fixtures/graph/facts.json`. `EvalGraphFixtures` puts the recordings in the enrichment cache under the url the gateway would ask for and runs the `Enricher` on a gateway that only serves that cache (`SourceGateway::cacheOnly()`), so a lookup without a recording fails instead of sending. It runs whatever the global enrichment switch says and needs no keys. The enrichments are stored like any other, so a rebuild replays them, and a second load adds nothing. After loading, the owned Warp records share one `Organization` node (q09, q15) and the directors of the films are shared `Artist` nodes (q07).

To add a recording, save the answer under the file name above and give the work its external id in `facts.json` or the CSV.

## Question type coverage

`make artisan ithildin:eval-report {run}` ends with the number of recorded answers per question type over all runs of the run's realm, and names the types that have none ("Types without a recorded answer: ..."). Run `make eval` once to cover every type, including the enriched-link and discovery questions, before comparing runs.
