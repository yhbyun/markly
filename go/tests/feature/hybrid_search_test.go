package feature_test

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"sync"
	"testing"

	"go.laravel.com/aitest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"app/agents"
	"app/database/factories"
	"app/models"
	"app/support/bookmarksearch"
	"app/tests"
)

// fakeMeili records what the app sends Meilisearch and answers every search with no hits.
type fakeMeili struct {
	mu        sync.Mutex
	searches  []map[string]any
	documents []map[string]any
}

func (f *fakeMeili) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	raw, _ := io.ReadAll(r.Body)
	f.mu.Lock()
	defer f.mu.Unlock()
	switch {
	case r.Method == http.MethodPost && strings.HasSuffix(r.URL.Path, "/search"):
		var body map[string]any
		_ = json.Unmarshal(raw, &body)
		f.searches = append(f.searches, body)
		_, _ = w.Write([]byte(`{"hits":[],"totalHits":0,"estimatedTotalHits":0}`))
	case r.Method == http.MethodPost && strings.HasSuffix(r.URL.Path, "/documents"):
		var docs []map[string]any
		_ = json.Unmarshal(raw, &docs)
		f.documents = append(f.documents, docs...)
		w.WriteHeader(http.StatusAccepted)
		_, _ = w.Write([]byte(`{"taskUid":1}`))
	default:
		w.WriteHeader(http.StatusAccepted)
		_, _ = w.Write([]byte(`{"taskUid":1}`))
	}
}

// onMeilisearch is a signed-in client whose search engine is a fake Meilisearch and whose
// embeddings are faked.
func onMeilisearch(t *testing.T, env ...map[string]string) (*laraveltest.Client, models.User, *fakeMeili, *aitest.EmbeddingsFake) {
	meili := &fakeMeili{}
	server := httptest.NewServer(meili)
	t.Cleanup(server.Close)
	vars := map[string]string{
		"SEARCH_ENGINE":          "meilisearch",
		"MEILISEARCH_HOST":       server.URL,
		"AI_EMBEDDINGS_PROVIDER": "ollama",
		"OLLAMA_EMBEDDING_MODEL": "paraphrase-multilingual",
	}
	for _, e := range env {
		for k, v := range e {
			vars[k] = v
		}
	}
	client := tests.New(t, laraveltest.Env(vars))
	embeddings := aitest.FakeEmbeddings(client)
	user := client.Create(factories.User)

	return client.ActingAs(&user), user, meili, embeddings
}

func TestTheSearchBoxSearchesByMeaningAndByWords(t *testing.T) {
	client, user, meili, embeddings := onMeilisearch(t)

	client.GetJSON("/api/bookmarks?q=" + url.QueryEscape("빵 굽기")).AssertOK()

	if len(meili.searches) != 1 {
		t.Fatalf("searches: %v", meili.searches)
	}
	got := meili.searches[0]
	hybrid, _ := got["hybrid"].(map[string]any)
	if hybrid["embedder"] != "embedding" || hybrid["semanticRatio"] != 0.5 {
		t.Errorf("hybrid: %v", got["hybrid"])
	}
	if vector, _ := got["vector"].([]any); len(vector) != 768 {
		t.Errorf("vector has %d numbers", len(vector))
	}
	if got["rankingScoreThreshold"] != bookmarksearch.MinScore {
		t.Errorf("rankingScoreThreshold: %v", got["rankingScoreThreshold"])
	}
	if filter := fmt.Sprint(got["filter"]); !strings.Contains(filter, fmt.Sprintf("user_id=%d", user.ID)) {
		t.Errorf("filter misses the owner: %s", filter)
	}
	embeddings.AssertGenerated(func(r aitest.RecordedEmbedding) bool {
		return r.Provider == "ollama" && r.Model == "paraphrase-multilingual" && r.Dimensions == 768 &&
			strings.Join(r.Texts(), "|") == "빵 굽기"
	})
}

func TestWhenTheQueryCantBeEmbeddedTheSearchBoxSearchesByWords(t *testing.T) {
	client, _, meili, embeddings := onMeilisearch(t)
	embeddings.RespondErr(errors.New("connection refused"))

	client.GetJSON("/api/bookmarks?q=sourdough").AssertOK()

	if len(meili.searches) != 1 {
		t.Fatalf("searches: %v", meili.searches)
	}
	if _, ok := meili.searches[0]["hybrid"]; ok {
		t.Errorf("the word search still sent hybrid: %v", meili.searches[0])
	}
	if _, ok := meili.searches[0]["vector"]; ok {
		t.Errorf("the word search still sent a vector")
	}
}

func TestTheAssistantSearchesByMeaningToo(t *testing.T) {
	client, _, meili, _ := onMeilisearch(t)
	scripted(client, "끝.", aitest.Call("search_bookmarks", map[string]any{"query": "bread"}))

	client.PostJSON("/api/ask", map[string]any{"question": "빵?"}).AssertOK()

	if len(meili.searches) != 1 {
		t.Fatalf("searches: %v", meili.searches)
	}
	if _, ok := meili.searches[0]["hybrid"]; !ok {
		t.Errorf("no hybrid: %v", meili.searches[0])
	}
	if meili.searches[0]["hitsPerPage"] != float64(agents.SearchLimit) {
		t.Errorf("hitsPerPage: %v", meili.searches[0]["hitsPerPage"])
	}
}

func TestTheDatabaseEngineSearchesByWordsWithoutEmbedding(t *testing.T) {
	client, user := actingUser(t)
	embeddings := aitest.FakeEmbeddings(client)
	ownBookmark(t, client, user, "Sourdough basics", "")

	client.GetJSON("/api/bookmarks?q=sourdough").AssertOK()

	embeddings.AssertNothingGenerated()
}

func TestSavingABookmarkSendsItsEmbedding(t *testing.T) {
	client, user, meili, embeddings := onMeilisearch(t, map[string]string{"SEARCH_QUEUE": "false"})

	client.PostJSON("/api/bookmarks", map[string]any{"url": "https://bread.example/", "title": "Sourdough basics", "description": "Starter and dough"}).AssertCreated()

	var doc map[string]any
	for _, d := range meili.documents {
		if d["title"] == "Sourdough basics" {
			doc = d
		}
	}
	if doc == nil {
		t.Fatalf("no document sent: %v", meili.documents)
	}
	vectors, _ := doc["_vectors"].(map[string]any)
	if v, _ := vectors["embedding"].([]any); len(v) != 768 {
		t.Errorf("_vectors.embedding has %d numbers", len(v))
	}
	if doc["user_id"] != float64(user.ID) {
		t.Errorf("user_id: %v", doc["user_id"])
	}
	embeddings.AssertGenerated(func(r aitest.RecordedEmbedding) bool {
		return strings.Join(r.Texts(), "|") == "Sourdough basics\n\nStarter and dough"
	})
}

func TestTheEmbeddedTextLeavesTheURLOutUnlessThereIsNothingElse(t *testing.T) {
	summary := "A starter guide."
	b := models.Bookmark{URL: "https://bread.example/", Title: "Sourdough", Summary: &summary}
	if got := b.SearchEmbeddingInput(); got != "Sourdough\n\nA starter guide." {
		t.Errorf("got %q", got)
	}
	if got := (models.Bookmark{URL: "https://bread.example/"}).SearchEmbeddingInput(); got != "https://bread.example/" {
		t.Errorf("got %q", got)
	}
}

func TestOnlyUpdatesToIndexedColumnsSyncTheBookmark(t *testing.T) {
	updated := func(columns ...string) model.Updated[models.Bookmark] {
		e := model.Updated[models.Bookmark]{}
		for _, c := range columns {
			e.Changes = append(e.Changes, model.Change{Column: c})
		}
		return e
	}
	for _, c := range []string{"title", "description", "summary", "url", "is_favorite"} {
		if !(models.Bookmark{}).SearchNeedsReindex(updated(c, "updated_at")) {
			t.Errorf("%s: no reindex", c)
		}
	}
	for _, c := range []string{"thumbnail_status", "thumbnail_path", "ai_status", "suggested_tags"} {
		if (models.Bookmark{}).SearchNeedsReindex(updated(c, "updated_at")) {
			t.Errorf("%s: reindexes", c)
		}
	}
}
