#!/bin/sh
# PHPUnit for the mutants of Infection. With --skip-initial-tests Infection sets them no memory limit,
# and one that never stops asking for memory brings the whole run down.
exec php -d memory_limit=512M vendor/bin/phpunit "$@"
