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
