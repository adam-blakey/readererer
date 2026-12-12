# Runs "$@", retrying up to 3 times with backoff when it exits 255 (ssh's code for a failed connection, which rsync and Deployer pass on).
retry() {
  local delay status
  for delay in 15 30 60 ''; do
    "$@" && return 0 || status=$?
    [ "$status" = 255 ] && [ -n "$delay" ] || return "$status"
    echo "::warning::The connection to the server failed; retrying in ${delay}s."
    sleep "$delay"
  done
}
