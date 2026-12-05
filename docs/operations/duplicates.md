# Duplicate check and merge candidates

```sh
make duplicate-check
make duplicate-check REALM=3
```

`ithildin:duplicate-check` (`make duplicate-check`) looks in every realm, or in one realm, for nodes of the same label with an equal normalised name (lowercase, trimmed, whitespace collapsed, diacritics stripped, so "Jan" and "jan " match) or an overlapping alias, and stores each pair once as a merge candidate. It prints how many new pairs it stored per realm and exits non-zero after the others when a realm fails. The scheduler container runs it every night at 03:30. Pairs an admin dismissed or merged are never stored again; open pairs that no longer match (for example after a merge elsewhere) are dropped.

The results are on **Admin > Merge candidates**:

- Realm admins see the open pairs of their active realm; global admins see every realm's pairs. Everyone else gets a 403.
- **Merge** folds the second node into the first through `NodeMerge` (edges keep their ids and provenance, names become aliases). **Dismiss** keeps both nodes and hides the pair for good.
- Global admins also see the relationship types of a realm with fewer valid edges than `ithildin.duplicates.rare_type_threshold` (default 3, `DUPLICATES_RARE_TYPE_THRESHOLD`), a hint at typos or near synonyms. Closed edges and `MENTIONED_IN` do not count.
