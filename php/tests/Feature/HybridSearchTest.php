<?php

use App\Ai\Tools\SearchBookmarks;
use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\MeilisearchEngine;
use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;

// The real Meilisearch engine class with a mocked client: each test sees the search
// parameters Scout sends, without a Meilisearch server or Ollama.
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->searches = [];

    $index = Mockery::mock(Indexes::class);
    $index->shouldReceive('rawSearch')->andReturnUsing(function (string $q, array $params) {
        $this->searches[] = $params;
        $ids = Bookmark::where('user_id', $this->user->id)->pluck('id');

        return ['hits' => $ids->map(fn ($id) => ['id' => $id])->all(), 'totalHits' => $ids->count(), 'hitsPerPage' => $params['hitsPerPage'] ?? 20, 'page' => $params['page'] ?? 1, 'totalPages' => 1];
    });
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('index')->andReturn($index);

    app(EngineManager::class)->extend('meilisearch-mock', fn () => new MeilisearchEngine($client, false, config('scout.meilisearch')));
    config(['scout.driver' => 'meilisearch-mock']);
});

test('a search box query is embedded and searched by meaning and words together', function () {
    Embeddings::fake();
    $bookmark = Bookmark::factory()->for($this->user)->createQuietly(['title' => 'Sourdough']);

    $this->getJson('/api/bookmarks?q='.urlencode('빵 굽기'))->assertOk()->assertJsonPath('items.0.id', $bookmark->id);

    $params = $this->searches[0];
    expect($params['hybrid'])->toBe(['embedder' => 'default', 'semanticRatio' => 0.5])
        ->and($params['vector'])->toHaveCount(768)
        ->and($params['rankingScoreThreshold'])->toBe(Bookmark::MIN_SCORE)
        ->and($params['filter'])->toContain('user_id='.$this->user->id);
    Embeddings::assertGenerated(fn (EmbeddingsPrompt $p) => $p->inputs === ['빵 굽기']
        && $p->provider->name() === 'ollama' && $p->model === 'paraphrase-multilingual');
});

test('when the query cannot be embedded, the search matches words only', function () {
    Embeddings::fake(fn () => throw new RuntimeException('Ollama is down'));
    Bookmark::factory()->for($this->user)->createQuietly(['title' => 'Sourdough']);

    $this->getJson('/api/bookmarks?q=bread')->assertOk()->assertJsonPath('total', 1);

    expect($this->searches)->toHaveCount(1)
        ->and($this->searches[0])->not->toHaveKey('hybrid')
        ->and($this->searches[0])->not->toHaveKey('vector');
});

test('the agent tool searches by meaning too, at most eight', function () {
    Embeddings::fake();

    SearchBookmarks::search($this->user, 'queue retry');

    expect($this->searches[0]['hybrid']['semanticRatio'])->toBe(0.5)
        ->and($this->searches[0]['hitsPerPage'])->toBe(SearchBookmarks::LIMIT);
});

test('the embedded text is the title, description and summary, or the url when they are empty', function () {
    $full = Bookmark::factory()->make(['title' => 'Octane', 'description' => 'Keeps the app warm', 'url' => 'https://a.test']);
    $full->summary = 'Workers stay in memory.';
    $bare = Bookmark::factory()->make(['title' => '', 'description' => null, 'url' => 'https://b.test']);

    expect($full->toSearchableEmbedding())->toBe("Octane\n\nKeeps the app warm\n\nWorkers stay in memory.")
        ->and($bare->toSearchableEmbedding())->toBe('https://b.test');
});

test('indexing a bookmark sends its embedding with the document', function () {
    Embeddings::fake();
    $sent = null;
    $index = Mockery::mock(Indexes::class);
    $index->shouldReceive('addDocuments')->once()->andReturnUsing(function (array $docs) use (&$sent) {
        $sent = $docs;
    });
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('index')->andReturn($index);
    app(EngineManager::class)->extend('meilisearch-mock', fn () => new MeilisearchEngine($client, false, config('scout.meilisearch')));
    app(EngineManager::class)->forgetDrivers();

    $bookmark = Bookmark::factory()->for($this->user)->createQuietly(['title' => 'Sourdough']);
    // Straight to the engine: the queued MakeSearchable job does the same on the worker.
    $bookmark->searchableUsing()->update(new Collection([$bookmark]));

    expect($sent[0]['_vectors']['default'])->toHaveCount(768)
        ->and($sent[0]['title'])->toBe('Sourdough');
});
