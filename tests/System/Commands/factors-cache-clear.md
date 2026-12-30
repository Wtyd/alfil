# Factor table — what `cache:clear` does with each name

Invariant: it deletes the caches of the jobs that were asked for and no others, says one line for each, and
ends with 1 if any of the names is not in the configuration.

| Factor | Classes |
|---|---|
| Names | none · a flow · two jobs with the same cache · one unknown and one that is not · only one unknown |
| The cache | is there · is not · another job has just deleted it |

| Names | There is | It deletes | It says | Exit |
|---|---|---|---|---|
| none | nothing | nothing | every job, `(not found)`; 0 deleted | 0 |
| a flow | the two caches of its jobs | the two | the two; 2 deleted | 0 |
| two jobs with the same cache | that one and another | that one | the first deletes it, for the second it is `(not found)`; 1 deleted | 0 |
| an unknown one first, then a job | its cache and another | its cache | that it does not know the first; 1 deleted | 1 |
| only an unknown one | two caches | **nothing** | that it does not know it, and that there are no jobs to clear | 1 |

Pathological: the last row. Without names, everything goes; a name with a typo in it is not the same as no
names.

`CacheClearCommandTest::it_says_what_it_does_with_each_name`, with caches that are a file. What each tool has
for a cache is another matter: the directories, the links in them and what PHPStan shares with others have
their own tests in that file.

# Factor table — what `cache:clear` never deletes

Invariant: a path that is, or contains, the project or a path of any job of the configuration stays as it was.
The rest of the caches are cleared, and the command ends with 1.

| Factor | Classes |
|---|---|
| The cache directory, against the project | is it · contains it · inside · outside |
| The cache directory, against a path of a job | is it · contains it · inside · a sibling whose name starts the same (`src-cache`) |
| How it is written | plain · with `./`, `..` and a trailing slash · a link · empty |
| Whose path it is | of the same job · of another one · of one that was not asked for |
| `paths` | a list · a string, which is only a warning |

| The cache directory | It deletes | Exit |
|---|---|---|
| is or contains the project | nothing of it | 1 |
| is or contains a path, however it is written and whoever it belongs to | nothing of it | 1 |
| inside a path or inside the project | it, whole | 0 |
| a sibling with the same prefix | it, whole | 0 |
| outside the project | it, whole | 0 |
| is not there, or is empty | nothing: `(not found)` | 0 |

Pathological: `.`, which emptied the project with its `.git`. The empty path is the opposite trap: `realpath('')` is
the working directory, and it is no cache directory at all.

`CacheClearProtectedPathsTest` and, from the binary, `CacheClearReleaseTest`. Everything happens in a directory of
the sandbox, with the project one level down, so that a guard that fails deletes nothing else.
