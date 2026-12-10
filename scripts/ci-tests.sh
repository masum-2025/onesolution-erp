#!/usr/bin/env bash
# CI: the test suite one folder at a time, each folder in its own PHP process.
# The whole suite in one process ran out of memory (1 GB) after a few minutes;
# a fresh process per folder starts clean, as the tests are run locally.
# Every folder runs even after a failure; the exit code says whether any failed.
# Reports: junit/<folder>.xml, for scripts/ci-annotate.php.
set -u

memory="${CI_TEST_MEMORY:-3G}"
mkdir -p junit
failed=()

run() {
    local target="$1" name="$2"
    echo "::group::${target}"
    if ! php -d memory_limit="${memory}" vendor/bin/pest "${target}" --log-junit="junit/${name}.xml"; then
        failed+=("${target}")
    fi
    echo "::endgroup::"
}

run tests/Unit Unit
# Test files directly in tests/Feature, then each folder under it.
loose=(tests/Feature/*.php)
if [ -e "${loose[0]}" ]; then
    for file in "${loose[@]}"; do
        run "${file}" "Feature-$(basename "${file}" .php)"
    done
fi
for dir in tests/Feature/*/; do
    run "${dir%/}" "$(basename "${dir}")"
done

if [ "${#failed[@]}" -gt 0 ]; then
    echo "Failed: ${failed[*]}"
    exit 1
fi
echo "All test folders passed."
