# Enterprise Search index mappings

Use the following command on the target site to inspect registered indexables. Add `--url=<site-url>` to select a subsite.

```sh
wp vip-search health validate-mappings
wp vip-search health validate-mappings --indexables=post,term --format=json --strict
```

The check reads Elasticsearch directly. It does not create indices. Inspection failures return a nonzero exit code. With `--strict`, any result other than `compatible` returns a nonzero exit code. Check the mapping as well as document counts. A term index can have the correct number of documents and still return no results for a filter on `taxonomy.raw`.

## Full indexing

```sh
wp vip-search index --indexables=term
```

The command checks only the targets selected by ElasticPress. Use the indexable slug for the content to rebuild. Omitting `--indexables` selects all registered indexables.

| Result | Behavior |
| --- | --- |
| compatible | Index in place. The sampled query fields match the stock types or the site’s filtered definition. Legacy indices with no active version flag can still be indexed in place. This check does not compare the entire schema. |
| missing | Create the index through ElasticPress with its settings and filtered mappings, then verify it before writing documents. Only a matching Elasticsearch index-not-found response qualifies. |
| dynamic | Build a separate version only when the sampled fields have the default dynamic string shape and the full mapping and settings match Elasticsearch defaults or exact settings applied by the VIP hourly health job. Custom fields such as geo points, custom analyzers, disabled source storage and aliases require review. |
| incompatible | Stop and review conflicting field types and customer mapping filters. |
| unknown | Warn and continue with the existing mapping. This includes custom indexables and ambiguous field omissions. |
| error | Check the Elasticsearch connection, response and permissions before retrying. |

## When repair requires review

Existing setup and explicit version commands retain their lifecycle. In particular, `--setup` deletes the selected index before recreating it. Subset indexing cannot create or repair an index. The command checks each batch’s selection and pagination. It also watches for changes from WordPress query hooks such as `pre_get_posts`, `posts_where_paged` and `pre_get_terms` that can affect both the sync and the verification count. If the query scope cannot be verified, review the filters before retrying. Mirrored migrations block automatic creation and repair. Network mode, aliases and existing inactive versions require manual review before replacing a dynamic mapping.

On multisite, automatic creation and repair of shared indices are blocked. A subsite can return all users without including roles from other sites. Review role coverage across the network before attempting a manual rebuild. The `--network-wide` and `--blog-ids` commands attempt every requested site and exit with an error listing any failed blog IDs.

## Verification and retries

The command checks all selected targets before starting. It creates each index just before reading its first batch. New and replacement indices must match the site's filtered types for the sampled fields. An unknown mapping fails verification on creation and retry, even when Elasticsearch acknowledged the PUT. The command refreshes each index and compares its document count with the initial selection and a fresh database query. Matching counts alone cannot prove that the same IDs were indexed.

A new version is registered only after successful creation and validation. If the command loses its connection after sending the mapping, rerun the same command. A retry can resume an unregistered index when its `_meta.vip_creation_id` matches the pending WordPress option and the index has no aliases. A conflicting or unrecognized index is left untouched. Check for a database restore or a concurrent build before proceeding. An empty replacement cannot be activated automatically.

The command rechecks physical index identities and active versions under a short lock shared with setup and version changes. Both `index --setup` and standalone `put-mapping` hold this lock while resolving the selected index, deleting it and sending the new mapping. Shared multisite targets also lock the main site and check network version metadata against the database. If the selected version changes before setup obtains the lock, review the active version before retrying.

A verification failure stops automatic activation. Check the command exit status even if ElasticPress printed a sync completion message. A newly created index can serve partial data after an error. The command tracks unfinished creation by index UUID so subsequent full runs repeat verification until it succeeds. Resolve the cause and rerun full indexing.

Inspect `wp vip-search index-versions list term` before retrying. A failed build can leave an inactive version. Verify ownership and state before removing it. After successful activation, the previous version remains available under the normal inactive-version cleanup policy.

The weekly content health job logs findings under `search_mapping_validation` in environments where health checks are enabled. It never triggers a rebuild. Run a full index on the affected site to repair a recognized dynamic mapping.
