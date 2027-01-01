use app::ai::{BookmarkAssistant, SEARCH_LIMIT, list_tags, search_bookmarks};
use app::models::{Bookmark, Tag, User};
use laravel::ai::{Agent, Reply};
use laravel::testing::prelude::*;

async fn bookmark(user: &User, title: &str, summary: Option<&str>, tags: &[&str]) -> laravel::Result<Bookmark> {
    let mut factory = Bookmark::factory().for_(Bookmark::user, user).create().title(title);
    if let Some(summary) = summary {
        factory = factory.summary(Some(summary.to_owned()));
    }
    let bookmark = factory.await?;
    for name in tags {
        let tag = match user.tags().filter(Tag::name.eq(*name)).first().await? {
            Some(tag) => tag,
            None => Tag::factory().for_(Tag::user, user).create().name(*name).await?,
        };
        bookmark.tags().attach(&tag).await?;
    }
    Ok(bookmark)
}

async fn search(user: &User, query: &str, tag: Option<&str>) -> laravel::Result<Vec<u64>> {
    let agent = BookmarkAssistant { user_id: user.id };
    let found = search_bookmarks(&agent, query.to_owned(), tag.map(str::to_owned)).await?;
    Ok(found.iter().map(|b| b.id).collect())
}

// The tools

#[laravel::test]
async fn search_finds_the_users_bookmarks_by_keyword(_app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let by_title = bookmark(&user, "Octane worker mode", None, &[]).await?;
    let by_summary = bookmark(&user, "A post", Some("FrankenPHP keeps workers warm."), &[]).await?;
    bookmark(&user, "Gardening", None, &[]).await?;

    // The database engine matches the query as one phrase; Meilisearch also matches single words
    // and meaning (tests/hybrid_search.rs checks what the tool sends it).
    assert_eq!(search(&user, "octane", None).await?, vec![by_title.id]);
    assert_eq!(search(&user, "frankenphp", None).await?, vec![by_summary.id]);

    let agent = BookmarkAssistant { user_id: user.id };
    let found = search_bookmarks(&agent, "frankenphp".into(), None).await?;
    assert_eq!(found[0].about, "FrankenPHP keeps workers warm.");

    Ok(())
}

#[laravel::test]
async fn search_never_returns_another_users_bookmarks(_app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let other = User::factory().create().await?;
    bookmark(&other, "Octane secrets", None, &["octane"]).await?;

    assert!(search(&user, "octane", None).await?.is_empty());
    assert!(search(&user, "", Some("octane")).await?.is_empty());

    Ok(())
}

#[laravel::test]
async fn search_filters_by_tag_and_treats_wildcards_as_text(_app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let tagged = bookmark(&user, "Queues", None, &["php"]).await?;
    bookmark(&user, "Queues in Go", None, &["go"]).await?;

    assert_eq!(search(&user, "", Some(" PHP ")).await?, vec![tagged.id]);
    assert!(search(&user, "%%", None).await?.is_empty());

    Ok(())
}

#[laravel::test]
async fn a_tag_name_is_a_filter_not_a_keyword_and_one_letter_words_work(_app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let sourdough = bookmark(&user, "Sourdough basics", None, &["baking"]).await?;
    let bread = bookmark(&user, "빵 굽기", None, &[]).await?;
    bookmark(&user, "Octane", None, &["php"]).await?;

    // The index holds no tags.
    assert!(search(&user, "Baking", None).await?.is_empty());
    assert_eq!(search(&user, "", Some("baking")).await?, vec![sourdough.id]);
    assert_eq!(search(&user, "빵", None).await?, vec![bread.id]);

    Ok(())
}

#[laravel::test]
async fn search_returns_at_most_eight_bookmarks(_app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    for i in 0..10 {
        bookmark(&user, &format!("Laravel tip {i}"), None, &[]).await?;
    }

    assert_eq!(search(&user, "laravel", None).await?.len() as u64, SEARCH_LIMIT);

    Ok(())
}

#[laravel::test]
async fn list_tags_shows_only_the_users_tags(_app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    bookmark(&user, "A", None, &["php", "octane"]).await?;
    bookmark(&user, "B", None, &["php"]).await?;
    bookmark(&User::factory().create().await?, "C", None, &["secret"]).await?;

    let tags = list_tags(&BookmarkAssistant { user_id: user.id }).await?;
    let got: Vec<(String, u64)> = tags.into_iter().map(|t| (t.name, t.count)).collect();
    assert_eq!(got, vec![("php".to_owned(), 2), ("octane".to_owned(), 1)]);

    Ok(())
}

// The endpoint

#[laravel::test]
async fn the_tools_run_for_the_signed_in_user(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let mine = bookmark(&user, "Octane", None, &[]).await?;
    bookmark(&User::factory().create().await?, "Octane secrets", None, &[]).await?;
    let fake = BookmarkAssistant::fake()
        .script([Reply::call("search_bookmarks", json!({ "query": "octane" })), Reply::text(format!("[#{}]", mine.id))])
        .prevent_stray_prompts();

    // The fake records only the question, not tool results, so the tests above check what the
    // tools return by calling them directly.
    app.post("/api/ask")
        .acting_as(&user)
        .json(json!({ "question": "Octane 글 있어?" }))
        .await
        .assert_ok()
        .assert_json(json!({ "sources": [{ "id": mine.id, "title": "Octane" }] }));

    fake.assert_tool_called("search_bookmarks");
    fake.assert_prompted(|prompt| prompt.text() == "Octane 글 있어?");

    Ok(())
}

#[laravel::test]
async fn the_answer_comes_back_with_the_cited_bookmarks_as_sources(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let octane = Bookmark::factory().for_(Bookmark::user, &user).create().title("Octane").url("https://laravel.com/docs/octane").await?;
    let queues = Bookmark::factory().for_(Bookmark::user, &user).create().title("Queues").url("https://laravel.com/docs/queues").await?;
    let answer = format!("Octane은 [#{}]에, 큐는 [#{}]와 [#{}]에 있어요.", octane.id, queues.id, octane.id);
    let _fake = BookmarkAssistant::fake().reply(answer.clone());

    app.post("/api/ask").acting_as(&user).json(json!({ "question": "워커 관련 글?" })).await.assert_ok().assert_json(json!({
        "answer": answer,
        "sources": [
            { "id": octane.id, "title": "Octane", "url": "https://laravel.com/docs/octane" },
            { "id": queues.id, "title": "Queues", "url": "https://laravel.com/docs/queues" },
        ],
    }));

    Ok(())
}

#[laravel::test]
async fn an_id_that_is_not_the_users_bookmark_never_becomes_a_source(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let theirs = Bookmark::factory()
        .for_(Bookmark::user, &User::factory().create().await?)
        .create()
        .title("Private")
        .await?;
    let _fake = BookmarkAssistant::fake().reply(format!("[#{}] 그리고 [#999999]", theirs.id));

    app.post("/api/ask")
        .acting_as(&user)
        .json(json!({ "question": "아무거나" }))
        .await
        .assert_ok()
        .assert_json(json!({ "sources": [] }))
        .assert_dont_see("Private");

    Ok(())
}

#[laravel::test]
async fn a_question_is_required_and_kept_short(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let fake = BookmarkAssistant::fake();

    app.post("/api/ask").acting_as(&user).json(json!({})).await.assert_status(422);
    app.post("/api/ask").acting_as(&user).json(json!({ "question": "a".repeat(501) })).await.assert_status(422);

    fake.assert_not_prompted();
    Ok(())
}

#[laravel::test]
async fn guests_cannot_ask(app: Application) -> laravel::Result<()> {
    let fake = BookmarkAssistant::fake();

    app.post("/api/ask").header("accept", "application/json").json(json!({ "question": "hi" })).await.assert_unauthorized();

    fake.assert_not_prompted();
    Ok(())
}

#[laravel::test]
async fn a_model_failure_or_an_empty_answer_is_a_502(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    {
        let _fake = BookmarkAssistant::fake().prevent_stray_prompts();
        app.post("/api/ask")
            .acting_as(&user)
            .json(json!({ "question": "hi" }))
            .await
            .assert_status(502)
            .assert_json(json!({ "message": "AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요" }));
    }
    let _fake = BookmarkAssistant::fake().reply("  ");
    app.post("/api/ask")
        .acting_as(&user)
        .json(json!({ "question": "hi" }))
        .await
        .assert_status(502)
        .assert_json(json!({ "message": "AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요" }));

    Ok(())
}

#[laravel::test]
async fn a_run_that_uses_every_step_still_answers(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let search = || Reply::call("search_bookmarks", json!({ "query": "빵" }));
    let _fake = BookmarkAssistant::fake()
        .script([search(), search(), search(), search(), Reply::text("찾지 못했어요.")])
        .prevent_stray_prompts();

    app.post("/api/ask")
        .acting_as(&user)
        .json(json!({ "question": "빵?" }))
        .await
        .assert_ok()
        .assert_json(json!({ "answer": "찾지 못했어요." }));

    Ok(())
}

#[laravel::test]
async fn asking_is_limited_to_ten_questions_a_minute(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let _fake = BookmarkAssistant::fake().reply_with(|_| "없어요.".into());

    for i in 0..10 {
        app.post("/api/ask").acting_as(&user).json(json!({ "question": format!("q{i}") })).await.assert_ok();
    }
    app.post("/api/ask").acting_as(&user).json(json!({ "question": "q11" })).await.assert_status(429);

    Ok(())
}
