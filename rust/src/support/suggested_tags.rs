//! Cleans the tags a model suggests for a bookmark.

/// How many suggestions are kept, whatever the model returns.
pub const MAX: usize = 3;

/// Normalizes the model's tags the way the bookmark form does, drops tags the bookmark already
/// has (`current`) or the form would reject, and caps the count.
pub fn clean(tags: Vec<String>, current: &[String]) -> Vec<String> {
    let mut names: Vec<String> = Vec::new();
    for tag in tags {
        let name = tag.trim().to_lowercase();
        if name.is_empty() || name.chars().count() > 30 || current.contains(&name) || names.contains(&name) {
            continue;
        }
        names.push(name);
        if names.len() == MAX {
            break;
        }
    }
    names
}
