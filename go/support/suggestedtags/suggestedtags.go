// Package suggestedtags cleans the tags a model suggests for a bookmark.
package suggestedtags

import (
	"slices"
	"strings"
	"unicode/utf8"
)

// Max is how many suggestions are kept, whatever the model returns.
const Max = 3

// Clean normalizes the model's tags the way the bookmark form does, drops tags the bookmark
// already has (current) or the form would reject, and caps the count.
func Clean(tags, current []string) []string {
	names := []string{}
	for _, tag := range tags {
		name := strings.ToLower(strings.TrimSpace(tag))
		if name == "" || utf8.RuneCountInString(name) > 30 || slices.Contains(current, name) || slices.Contains(names, name) {
			continue
		}
		names = append(names, name)
		if len(names) == Max {
			break
		}
	}

	return names
}
