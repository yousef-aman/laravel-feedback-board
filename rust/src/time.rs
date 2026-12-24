use laravel::time::Timestamp;

/// A time as the API writes it: `2026-06-15T12:30:00+00:00`.
pub fn iso(time: Timestamp) -> String {
    time.strftime("%Y-%m-%dT%H:%M:%S+00:00").to_string()
}
