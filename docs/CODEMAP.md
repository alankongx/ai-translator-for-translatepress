# 代码地图（CODEMAP）

改代码前先读这份，改完同步更新。版本：0.6.6（0c8d897）基础上整理，0.7.0 各批改动在第 7 节追加（第 4 批「小白版首页」2026-12-20，收尾一批 2026-12-22）；站点地图同步（2026-12-19 并入）在第 8 节；「用自己的 AI 来翻」（0.8.0，2026-12-23）在第 9 节。
行数是 0.6.6 时的，仅作规模参考（站点地图的 9 个文件是并入时的行数）。

## 1. 目录与分层

- `ai-translator-for-translatepress.php`：主文件。版本常量、按顺序加载类、启用/停用钩子，然后 `AITP_Plugin::instance()->boot()`。
- `uninstall.php`：卸载。`AITP_Schema::uninstall()` 加清全部 cron（0.7.0 起含 `aitp_queue_sync_tick`，0.8.0 起含 `aitp_agent_purge`）。
- `includes/core/`：纯逻辑，不依赖 WP。22 个文件，是翻译核心、校验、协议、熔断，以及队列/体检/自动修复/站点地图/花费/日志/自己的 AI 的纯规则。
- `includes/providers/`：接口适配。3 个文件：基类、Gemini 原生、OpenAI 兼容。
- `includes/wp/`：WP 集成。38 个文件，含 TP 引擎、存储、传输、队列、页面映射、清缓存、体检/修复/回滚/自动修复/测试记录、站点地图同步（6 个 + 1 个兼容函数文件）、后台页、命令行、更新器、schema。
- `admin/assets/`：`admin.js`（接口类型/服务联动，五个「从本页立即推进」轮询，第五个是读子地图；0.7.0 第 4 批加首页的保存并测试、逐项检查、「修旧译文」每秒推进、复制网址；0.8.0 加连接自己的 AI、撤销时每秒推进；共 20,431 字节，单元测试卡着上限 20,480 字节，再加东西要先瘦身或拆文件）、`admin.css`。
- `languages/`：`.pot` 和 zh_CN 的 `.po/.mo/.l10n.php`（0.8.6：1,421 条，全部已译；`php dev/tools/i18n.php missing` 查漏、`build` 生成 .mo 和 .l10n.php，`.pot` 用 `wp i18n make-pot` 生成）。
- `tests/`：`run.php`、`bootstrap.php`、`results.json`、`lib/{harness,fakes}.php`、`fixtures/private`、`unit/` 下 19 个：agent / already-target / audit / autofix / breaker / home / log / protocol / providers / queue / segmenter / sitemap / spend / translator / v070-interfaces / v070-queue / v070-repair / validator（`test-home` 是首页：价格、花费、时间、CDN、表格单元格、首页文字不带术语）。
- `dev/`：`build-zip.sh`、`mock-llm/server.js`、`e2e/`（docker 本机 WP+TP 3.3.9）、`tools/`（okay-scan、okay-audit-scan、okay-bad-scan、build-okay-fixtures.py、okay-build-phase4.py）。
- `docs/`：架构与维护.md、开发计划.md、测试报告-第一/二/三期、CODEMAP.md（本文件）。

## 2. 每个文件一行（`includes/` 下 63 个 PHP 文件全覆盖）

### core（22）

| 文件 | 行数 | 职责 | 关键入口 |
|---|---|---|---|
| core/class-aitp-translator.php | 1432 | 翻译总流程：退避/缓存→拆段→分批→请求→解析→逐条校验→整批判断→接受或重试→拼回→写失败/待复核/缓存/日志 | `translate()`、`accept_or_retry()`、`suspect_response()`、`echo_counts()`、`payload_extra()` |
| core/class-aitp-validator.php | 925 | 单条校验（硬/软） | `check()`、`hint()`；私有 `untranslated()`、`already_in_target()`、`adapted()`、`sentence_like()`、`brand_case_hits()` |
| core/class-aitp-text.php | 792 | 文本工具（文字系统用 `\p{sc=…}`，PCRE2 10.40 起 `\p{…}` 会按扩展归属误判阿语字符） | `is_tag_fragment()`、`runs_within()`、`placeholder_patterns()`、`is_structured_data()`、`numbers()`、`script_counts()`、`sentence_count()`、`term_regex()`、`latin_words()` |
| core/class-aitp-markup.php | 274 | HTML 标签切分与比对 | `tokenize()`、`signatures()`、`is_markup_only()`、`has_readable_attributes()`、`is_balanced()`、`text_only()`、`no_translate_texts()` |
| core/class-aitp-protocol.php | 289 | 提示词与 JSON 协议 | `system_prompt()`、`user_payload()`、`json_schema()`、`gemini_schema()`、`parse()` |
| core/class-aitp-segmenter.php | 131 | 长文拆段/拼回 | `split()`、`join()` |
| core/class-aitp-batcher.php | 63 | 分批与输出预算 | `build()`、`max_output_tokens()` |
| core/class-aitp-circuit-breaker.php | 214 | 全站共用熔断器，状态存选项 `aitp_breaker` | `allow()`、`success()`、`failure()`、`reset()` |
| core/class-aitp-rules.php | 294 | 保护词、保护格式、术语表 | `default_patterns()`、`extract_codes()`、`is_code_only()`、`is_size_string()`、`parse_glossary()`、`glossary_for()`、`version()` |
| core/class-aitp-languages.php | 357 | 语言信息（文字系统、是否无空格连写） | `info()`、`all_scripts()`、`joins_without_spaces()`、`base_codes()` |
| core/class-aitp-claims.php | 211 | 「宣传说法」词表 | `lexicon()`、`concepts_in()` |
| core/class-aitp-pair-checker.php | 223 | 体检的 AI 复核 | `check()`、`system_prompt()` |
| core/class-aitp-contracts.php | 190 | 存储/传输接口和内存实现，供单测与 WP 实现 | `AITP_Transport`、`AITP_Quota`、`AITP_Caps_Store` 等 |
| core/class-aitp-queue-logic.php | 257 | 队列纯规则：访问后状态（`REVISIT = 55` 秒回访、`locked` 不算完成、`LONG_WAIT`）、签名与校验、路径规范化、预算 | `decide()`、`partial_delay()`、`canonical_path()`、`sign()`、`check()`、`budget_block()` |
| core/class-aitp-audit-logic.php | 1273 | 体检纯规则；分档（0.7.0：`TIER_A_CODES` 等、`tier()`、`tier_sql()`） | `tier()`、`tier_sql()`、`only_bad()`、`same_original()`、`check_row()`、`structured_problem()`、`shared_suspects()`、`similar()`、`neighbor_ranges()`、`shift_like()`、`visit_pages()`、`page_key(s)()`、`as_stored()`、`unchanged()`、`again()`（修之前再核一遍）、`native_identical()`、`reset_block()`、`is_accepted()`、`cover_pages()`、`restore_block()`、`verdict()`、`parse_import()`；按规则修（12-23）：`QUICK_CODES`、`quick_fix()`、`restore_lead()`、`drop_extra_period()`、`quick_sql()`、`quick_only_sql()`、`product_code_missing()` |
| core/class-aitp-sitemap-logic.php | 761 | 站点地图纯规则（从独立插件 1.1.0 的 Core + Validation 搬来，结果不变）：一组 `<url>` 先用 `scan()` 按 SEO Pack 的规整写法快读（正则，同一组里重复的语言链接只拆一次），不是这种写法的交给 `read()`（DOM，和原来一样）；网址/语言规范化、时间解析、指纹、改写一组 `<url>` 里的 `<lastmod>`、CSV 和登记行校验、先后判断；另有索引日期、索引里的子地图清单、「谁管事」判断。异常类 `AITP_Sitemap_Error`（原因码 + 行号）、`AITP_Sitemap_Failure` | `fragment()`、`signature()`、`index_date()`、`index_files()`、`csv()`、`rows()`、`from_text()`、`follow()`、`fingerprint()`、`decide()` |
| core/class-aitp-sitemap-feed-logic.php | 150 | 修复批次里哪些行算数、怎么合成每页一条登记行、手工批次的页面是否都回访过 | `counts()`、`own_pages()`、`records()`、`visited()`、`evidence()`、`batch_of()` |
| core/class-aitp-home-logic.php | 705 | 首页（0.7.0 第 4 批）的纯规则：首页三种样子和三步走到哪、顶部横条、AI 服务设置和指纹、试翻的句子和问题分类、从右到左判断和修正、旧插件钩子分类、价格表解析和花费估算、时间和美元的写法、CDN 识别、表格单元格防公式、写回 TP 设置后的核对、术语检查 | `view()`、`steps()`、`banners()`、`service_settings()`、`fingerprint()`、`test_problem()`、`is_rtl()`/`html_dir()`/`force_rtl()`/`rtl_verdict()`、`hook_kind()`、`default_prices()`/`parse_prices()`/`price_for()`/`cost()`/`month_usage()`/`estimate_cost()`、`usd()`、`duration()`、`cdn_name()`、`csv_cell()`、`changed_keys()`、`check_counts()`、`jargon()` |
| core/class-aitp-autofix-logic.php | 263 | 自动修复纯规则（0.7.0：连续 2 轮没进展 / 10 轮 / 访问满 30 分钟才判定，批数默认 1，样本页 24） | `clean_settings()`、`default_cap()`、`stalls()`、`after_pass()`、`judge()`（ok / english_saved / too_many_failures / many_left）、`post_id_in()`、`spellings()`、`sample_pages()`、`visit_stop()`、`is_english()` |
| core/class-aitp-spend-logic.php | 206 | 花费纯规则：一次调用的钱加到当天当语言那一行（按当时的价格记 `usd`，另记已计价的 `pin` / `pout`）、按月和按语言合计、每月上限的写法检查、下月 1 号（UTC） | `add()`、`row_cost()`、`sum()`、`by_language()`、`dearest()`、`clean_cap()`、`next_month()`、`unanswered()`（没等到回答的请求按估算计费） |
| core/class-aitp-log-logic.php | 74 | 日志纯规则：每种事件归到哪一类（筛选用）、一行详情压成短文字 | `EVENTS`、`topic()`、`summary()` |
| core/class-aitp-agent-logic.php | 773 | 「用自己的 AI 来翻」的纯规则（0.8.0）：JSON-RPC 收发、四个工具的定义和给 AI 的说明、哪些文字不用翻、一包装多少、交上来的逐条怎么判、什么时候整包不要 / 停下、给 AI 的话术、钥匙、三种工具的配置 | `rpc()`、`tools()`、`entries()`、`needs_none()`、`fits()`、`judge()`、`tally()`、`why()`、`say()`、`ahead()`、`stage()`、`examples()`、`new_key()`、`find_key()`、`configs()`；`INSTRUCTIONS`、`RULES` |

### providers（3）

| 文件 | 行数 | 职责 | 关键入口 |
|---|---|---|---|
| providers/class-aitp-provider.php | 427 | 提供方基类：错误分类、能力降级识别、指纹、脱敏 | `classify_error()`、`detect_unsupported()`、`fingerprint()`、`redact()`、`without_secrets()`（去掉密钥、签名、一次性参数，日志下载也用它）、`error_result()` |
| providers/class-aitp-provider-gemini.php | 252 | Gemini 原生接口 | `build_request()`、`parse_response()`、`downgrade()`、`thinking_config()`、`thinking_reserve()` |
| providers/class-aitp-provider-openai.php | 303 | OpenAI 兼容接口（预设：OpenAI、DeepSeek、智谱、OpenRouter、Groq、自定义） | `presets()`、`default_caps()`、`build_request()`、`parse_response()`、`downgrade()`、`thinking_reserve()` |

### wp（39）

| 文件 | 行数 | 职责 | 关键入口 |
|---|---|---|---|
| wp/class-aitp-plugin.php | 359 | 接线：注册 TP 引擎（TP ≥ 3.3.5）、建翻译器、关掉 TP 引号标点改写、记下已注册短代码、每日清理、保留其它引擎设置、注册 WP-CLI | `tp_supported()`、`visitor_waits()`（有没有访客在等）、`page_text_turn()`（TP 是否轮到正文）、`disable_tp_rewrite()`、`remember_shortcodes()`、`boot()`、`add_engine()`、`add_engine_class()`、`translator()`、`time_budget()`、`activate()`、`deactivate()`、`keep_other_engine_settings()`、`daily_cleanup()`、`heal_cron()` |
| wp/class-aitp-tp-engine.php | 189 | TP 引擎类（继承 `TRP_Machine_Translator`） | `translate_array()`、`get_chunk_size()`、`get_supported_languages()`、`get_api_key()`、`check_api_key_validity()`、`test_request()`（返回空数组） |
| wp/class-aitp-settings.php | 459 | 设置默认值/读取/清洗、Key 加解密、地址校验、构建 provider 与 rules | `get()`、`sanitize()`、`provider()`、`rules()`、`is_configured()`、`api_key()` |
| wp/class-aitp-wp-stores.php | 355 | WP 存储实现：`AITP_WP_Cache`、`AITP_WP_Failures`、`AITP_WP_Review`、`AITP_WP_Log`、`AITP_WP_Option_State`、`AITP_WP_Caps`（选项 `aitp_caps`，设置变更和测试连接时清空）、`AITP_WP_Usage`（选项 `aitp_usage`，按天的 Token 用量）、`AITP_TP_Quota`（TP 日计数器） | 由 `AITP_Plugin::translator()` 注入 |
| wp/class-aitp-wp-transport.php | 282 | HTTP 发送，按并发数分波 | `send()`、`single()`（`wp_remote_post`）、`multi()`（`Requests::request_multiple`）；并行请求先过 `WP_HTTP_BLOCK_EXTERNAL` 和 `pre_http_request`（`wp_args()`、`from_wp()`） |
| wp/class-aitp-schema.php | 385 | 13 张表的 dbDelta 与卸载（`VERSION='12'`） | `maybe_upgrade()`（plugins_loaded@5）、`upgrade_to_7()`、`upgrade_to_8()`、`install()`、`uninstall()`、`table()`、`map_key()` |
| wp/class-aitp-db-error.php | 40 | 「数据库没响应」这件事（0.8.0）：读完 `check()`、写完 `saved()`，没成就抛出来，不让「没读到」被当成「没有」（约定见第 7 节最后一条） | `check()`、`saved()` |
| wp/class-aitp-lock.php | 116 | 跨请求互斥锁：`INSERT IGNORE` 抢锁、过期用条件 UPDATE 接管、只删自己的值 | `acquire()`、`release()`、`holds()`、`holder()`、`parse()` |
| wp/class-aitp-batches.php | 190 | 修复批次记录（0.7.0，表 `aitp_batches`，一批一行；旧选项 `aitp_repair_batches` 升级时复制、保留） | `all()`、`get()`、`save()`、`insert_missing()`、`auto_unjudged()`、`since()`、`delete()` |
| wp/class-aitp-tasks.php | 105 | 后台任务的待办列表存表（页面映射计划 `map`、清缓存列表 `purge`；0.8.0：给自己的 AI 的 `agent`、留给人看的 `agent_no`） | `add()`、`first()`、`remove()`、`count()`、`clear()` |
| wp/class-aitp-queue.php | 1527 | 补翻队列：分步页面列表、指定页面优先、内部访问自检、worker、签名访问发送与接收、映射回报 | `sync()`、`sync_start()`/`sync_step()`/`sync_tick()`、`start_target()`/`start_pages()`/`entries_for()`/`targets()`/`clear_targets()`、`loopback_test()`、`estimate()`、`published_languages()`、`run()`、`tick()`、`process()`、`visit()`、`maybe_warm()`（plugins_loaded@1）、`map_strings()`、`requeue*()`、`requeue_urls()`、`next_item()`、`collect()`、`save_report()` |
| wp/class-aitp-pagemap.php | 866 | 页面映射：只读签名访问，记录「页面↔词典行」；查单页还剩哪些没译；按需取样本页；给没页面的错译猜页面 | `check()`、`plan()`、`sample_plan()`、`likely_plan()`、`posts_named()`（文字是哪篇文章的标题）、`start()`、`step()`、`tick()`、`map_one()`、`pages()`、`export()`、`pages_of_rows()`（每行最多 20 页，报 `wide`；不含已删的页面）、`is_gone()` / `mark_gone()`（插件报到的 404/410 才算已删） |
| wp/class-aitp-cache-purge.php | 573 | 按网址清页面缓存（LiteSpeed/W3TC/WP Super Cache/WP Rocket/SiteGround/Cache Enabler/Nginx Helper/Varnish/WP Fastest Cache/WP-Optimize/Hummingbird），原写法和规范写法都清，长列表存 `aitp_tasks` 走 cron；只能整站清的（Breeze、Cloudflare 插件、Kinsta、WP Engine）等翻译停 10 分钟后清一次，最晚 2 小时（选项和 cron 都叫 `aitp_purge_whole`） | `urls()`、`site()`（整站清一次）、`tick()`、`purge_now()`、`detected()`（`per_url` / `whole` / `whole_only`）、`whole_later()`、`whole_tick()`、`cloudflare_actions()`、`encoded()`、`litespeed_all()` |
| wp/class-aitp-audit.php | 3585 | 体检、发现、候选导入、已验收清单、修复、回滚、写入锁、AI 复核 | `start_scan()`/`step()`/`tick()`、`recheck()`/`recheck_due()`（更新后重查）、`find()`/`ids_for()`/`counts()`/`lang_counts()`、`import()`、`protect()`/`unprotect()`、`repair_blocker()`、`repair()`、`rollback()`（`only_bad`）、`rollback_since()`、`visit_batch()`、`batches()`、`backup_export()`、`autofix_pick()`、`batch_urls()`、`urls_left()`（下一轮去哪些页面）、`homeless()`（不在任何已知页面上的错译）、`post_page()`、`batch_check()`（分类 ok / wrong / english / refused / left / duplicate / manual / gone）、`batch_changes()`（站点地图自动登记用：复查通过的正文行、改前改后的译文、`content_pages()` 找到的页面——只看 TP 的 `post_parent_id`，不看页面映射）、`tp_skips()`、`row_accepted()`、`ai_check()`、`write_lock()`；按规则修：`quick_count()`、`quick_fix()`、`set_finding()`、`rules_validator()` |
| wp/class-aitp-autofix.php | 1013 | 分批自动修复状态机（先找页面 `mapping` → 接管孤儿批次 → 一批 → 多轮访问（第 2 轮起只走还没翻完的页面）→ 判定；整次运行结束清一次全站缓存） | `settings()`、`save_settings()`、`start()`、`stop()`、`tick()`、`step()`、`round_urls()`（这一轮走哪些页面）、`blocker()`；每次运行先跑按规则修（状态 `quick`，动作 `aitp_quick_fixed`） |
| wp/class-aitp-journal.php | 641 | 测试记录：TP 保存时记「之前」状态，撤销，新增行 | `boot()`、`start()`/`stop()`、`translated()`、`on_save()`（TP 原样存的行不记）、`on_gettext_queue()`、`finish_gettext()`、`rolled_back()`、`undo_blocker()`、`undo()`、`summary()`、`new_rows()` |
| wp/class-aitp-admin.php | 1185 | 后台主类：菜单、页签分发、设置页、状态与日志、待复核、连接测试、全后台提示、TP 页状态卡 | `render()`、`render_settings()`、`render_status()`、`render_review()`、`render_test_result()`、`notices()`、`tp_status_card()`、`reason_text()`、`code_label()`、`language_label()`、`nonce_field()`（所有后台表单用它，不产生重复 id）、`csv_row()`、`handle_test()` 等 |
| wp/class-aitp-admin-log.php | 196 | 「状态与日志」页签里的日志：按内容 / 级别 / 语言筛选、网站时区、翻页、下载 CSV（最多 50,000 条，去掉密钥和签名） | `boot()`、`render()`、`download()` |
| wp/class-aitp-spend.php | 155 | 每月花费上限（设置 `month_cap`，美元，空 = 不限）：到了没有、还剩多少、下月哪天继续；价格表里没有的型号按表里最贵的算；到上限后安排把没翻的行放回（进度存在选项 `aitp_month_cut`，换了上限重新算） | `cap()`、`month()`、`left()`、`rows()`（还够修几行）、`reached()`、`next_month()`、`blocked()`、`cut_later()`、`cut_state()`、`changed()` |
| wp/class-aitp-admin-queue.php | 573 | 「补翻队列」页签：概况（列表进度、预计、页面缓存、内部访问）、指定页面（查还剩哪些没译、优先补翻） | `render()`、`render_pages_box()`、`handle()`、`sync_message()`、`loopback_hint()`、`ajax_step()` |
| wp/class-aitp-admin-audit.php | 1102 | 「体检与修复」页签（0.7.0：三档总览、默认只看第一档、「全部改回」只改第一档、「只翻这批页面」） | `render()`（含 `render_autofix/list/purge/batches/import/settings`）、`handle()`、`download_backup()`、`ajax_step()`、`ajax_autofix_step()`、`once_field()`、`form_used()`、`action_record()` |
| wp/class-aitp-admin-pages.php | 385 | 「页面映射与测试记录」页签 | `render()`、`render_map()`、`render_journal()`、`handle()`、`download()`、`ajax_step()` |
| wp/class-aitp-cli.php | 1118 | `wp aitp` 五个单独的命令（`status`、`test`、`doctor`、`switch`、`switch-back`）和六组命令（队列加 `target`、`check`、`selftest`；`audit rollback --only-bad / --since`、`map start --sample`；`sitemap status / read / import / undo / mode / feed`）；另有 `AITP_CLI_Amss`（`wp amss import / status / undo`，老命令的别名）。会清空、回滚、撤销的命令没有终端时要 `--yes`；打错子命令报错并列出可用的 | `queue()`、`audit()`、`autofix()`、`map()`、`journal()`、`sitemap()`、`sitemap_run()`、`status()`、`test()`、`doctor()`、`switch()`、`switch_back()`、`confirm()`、`unknown()` |
| wp/class-aitp-sitemap.php | 451 | 站点地图同步的总开关和唯一入口（依赖：Yoast、TranslatePress、SEO Pack、DOM、64 位 PHP，`missing()`；SEO Pack 靠类 `TRP_IN_Seo_Pack` / 函数 `trp_in_sp_run` 认，`seo_pack()`）：判断状态（off / standalone / missing / newer / upgrade / failed / install / ready）、挂桥接、按需建表、接手、老表升级、登记 / 撤销 / 切模式、原因码转文字；全局函数 `aitp_sitemap_record()` | `boot()`、`state()`、`owner()`、`hook()`（plugins_loaded@31）、`ensure()`（admin_init / aitp_daily / WP-CLI）、`upgrade()`、`record()`、`undo()`、`set_mode()`、`settings()`、`standalone_active()`、`standalone_installed()`、`explain()` |
| wp/class-aitp-sitemap-store.php | 514 | 存储，表和列与独立插件 1.1.0 完全一样（`amss_maps` / `amss_routes` / `amss_events`，选项 `amss_schema`=2）；所有写入先锁 `control` 行 | `install()`、`upgrade($backup)`、`active()`、`mode()`、`dates()`、`maps()`、`stats()`、`history()`、`export()`、`observe()`、`routes_of()`、`review()`、`record()`、`undo()`、`batch_counts()`、`batches_for()`（只含某个证据编号的有效批次，回滚时兜底用）、`drop()` |
| wp/class-aitp-sitemap-bridge.php | 198 | 挂 Yoast 和 SEO Pack 的 5 个过滤器；观察模式只记网址，同步模式改 `<lastmod>` 和索引日期；任何异常都原样放行 | `register()`、`dynamic_xml()`、`begin()`、`fragment()`、`finish()`、`index()` |
| wp/class-aitp-sitemap-feed.php | 331 | 修复后自动登记：自动修复判定完触发、手工批次页面回访完后清扫、整批回滚时撤销；没登记上的进 `aitp_tasks`（job `sitemap`），结果写进批次记录的 `sitemap` 键 | `boot()`、`feed()`、`sweep()`、`on_checked()`、`on_rollback()`、`pending()`、`retry()`、`reason_text()` |
| wp/class-aitp-sitemap-scan.php | 163 | 「读一遍全部子地图」：服务器自己请求地图索引和每张子地图（只限本站地址），分步、有进度 | `start()`、`step()`、`run()`、`state()`、`text()` |
| wp/class-aitp-admin-sitemap.php | 742 | 「站点地图同步」页签：状态卡、三步引导、没登记上的、最近批次、更多；修复记录表里的「站点地图」一格；老地址跳转（挂 `admin_page_access_denied` 和 WordPress 7.2 新加的 `wp_admin_page_not_found`） | `render()`、`handle()`、`download()`、`ajax_read()`、`batch_cell()`、`old_address()` |
| wp/aitp-sitemap-compat.php | 29 | 老函数 `amss_record_verified_changes()`，只在独立插件的文件不在站上时加载（老命令 `wp amss` 不受这条限制，独立插件没启用就有） | — |
| wp/class-aitp-admin-home.php | 1670 | 首页（0.7.0 第 4 批）：没设置时 3 步（连上 AI 服务 → 开始使用 → 完成，可选「现在把全站翻好」）；平时三块数字（今天翻译了、本月花费、没翻完的外语页面）、「AI 拿不准」一行、修旧译文卡片（没检查 / 检查中 / 结果 / 修复中 / 修好了）、站点地图卡片（一个开关）、上线前检查、页脚（修改、换回原来的翻译服务、专业工具）；`tab=` 其它值照旧进专业工具 | `render()`、`facts()`、`numbers()`、`handle()`（admin-post `aitp_home`，`do=` save / start / check / fill / pause_fill / count / scan / fixall / fix_pause / fix_resume / fix_undo / fix_list / sitemap_on / sitemap_off / switch_back / rtl_on / rtl_off / resume / mt_on / onboarding_done）、`ajax()`（AJAX `aitp_home`，`do=` save / test / check / fix_step）、`action_button()`、`language_names()`、`write_tp_settings()` |
| wp/class-aitp-connection-test.php | 136 | 第 1 步「保存并测试」：每种语言试翻一句，结果按设置指纹存（`aitp_home_test`），换设置就作废 | `run()`、`state()`、`record()`、`forget()`、`fingerprint()`、`problem_text()` |
| wp/class-aitp-selfcheck.php | 432 | 上线前检查（只看不改，每项一个 AJAX）：TranslatePress、AI 服务、环境、内部访问、定时任务、从右到左、语言文件、旧翻译插件还在做的事、限额；从右到左修正（设置 `rtl_fallback`） | `boot()`、`items()`、`run()`、`result()`、`has_red()`、`old_engine()`、`page_hooks()`、`rtl_locale()`、`rtl_html()` |
| wp/class-aitp-switch.php | 185 | 开始使用 / 换回原来的翻译服务：切换前存 TP 设置快照（最近 3 份），切换一次写完并核对；停用本插件时暂停自动翻译、再启用时恢复 | `switch_to()`、`switch_back()`、`backups()`、`latest()`、`backup_engine()`、`backup_label()`、`backup_available()`、`on_deactivate()`、`on_activate()` |
| wp/class-aitp-fixall.php | 308 | 首页「全部修好」：用现成的分批自动修复，先试修一批（最多 50 段），判定通过后在 `aitp_repair_checked` 里改成每批 200 段、不限批数；整次撤销用 `rollback_since()`；修后清单（CSV）、改动页面网址、CDN 识别 | `boot()`、`start()`、`checked()`、`stage()`、`undo()`、`wrong_by_lang()`、`cost()`、`urls()`、`cdn_probe()`、`send_list()`；`quick_fixed()`（按规则修好的计数） |
| wp/class-aitp-updater.php | 173 | GitHub releases 自动更新 | `check()`、`info()`、`release()` |
| wp/class-aitp-agent.php | 2589 | 「用自己的 AI 来翻」的状态机（0.8.0）：钥匙、领活、交活、写库、按规则顺手修、清缓存、撤销、数还剩多少、前后对照、改动清单 | `connect()`、`disconnect()`、`auth()`、`call()`（四个工具的入口）、`go_on()`、`pause()`、`set_limit()`、`undo_start()`、`undo_step()`、`todo()`、`count_step()`、`samples()`、`send_csv()`、`busy()`、`hold()` / `is_paused()` / `rolled_back()`（别处回滚时）、`purge_tick()`（后台收尾：清缓存、接着撤销）；私有 `gate()`、`hand()`、`take_fix()`、`take_new()`、`spare()`（同一段原文好几行）、`waiting()`、`once_more()`、`submit()`、`write()`、`by_rule()`、`settle()`（补数）、`halt()` / `refused()`（数据库写不进） |
| wp/class-aitp-agent-api.php | 130 | 给 AI 工具的接口 `POST /wp-json/aitp/v1/mcp`（只懂协议，不做业务；没连任何工具时不注册；公开的地址清单 `/wp-json/` 里看不到它） | `boot()`、`register()`、`handle()`、`url()`、`unlisted()` |
| wp/class-aitp-admin-agent.php | 598 | 首页「用我自己的 AI 来翻」卡片：各阶段的样子、连接三步、前后对照、更多（上限、已连接的工具），后台动作和 AJAX | `card()`、`handle()`、`ajax()`；私有 `panel()`、`steps()`、`tiles()`、`samples()`、`notes()`、`buttons()`、`more()` |


### 其它入口

- `ai-translator-for-translatepress.php`：主文件，加载与钩子。
- `uninstall.php`：卸载。
- `admin/assets/admin.js`、`admin.css`：见第 1 节。
  - **样子（0.8.3）**：`admin.css` 最后一段「Look」只改样子，不改页面结构、文字和功能。颜色、圆角、阴影都是 `.aitp-wrap` 上的变量（`--aitp-accent` 等），要换色只改那一行。卡片的状态用标题前的小圆点表示，不再用左边的色条；专业工具的 `.form-table`、`.widefat` 各是一张卡片，页签是下划线式。别的插件在本页的通知（`.notice`）里的按钮不改。规则写在前面那几段老样式之后，靠后写的赢；改老样式时注意别被这一段盖掉。
  - **连接傻瓜式（0.8.4）**：首页「连接我的 AI」不再先选工具。面板第一屏只有一个按钮「生成这段话」（表单里藏着 `tool=ai`），点了以后 `AITP_Admin_Agent::ajax('agent_connect')` → `AITP_Agent::connect()`（`ai` 按 `other` 存钥匙）→ `AITP_Agent::paste_text()` 拼出给 AI 看的一段话（地址、钥匙、怎么打招呼、怎么领活交活、发不了网络请求时怎么把网站加进自己的设置），放进 `copy_box(…, true)`（主按钮「复制这段话」）。这段话写在 `class-aitp-agent.php` 里而不是首页类里：它是给 AI 读的，里面必须有技术词，不归「首页不许出现技术词」那条测试管；它跟着后台语言翻译，AI 就用同一种语言回话。AI 第一步 `initialize` 报上自己的名字，卡片上的「Codex / Claude Code」由 `tool_name()` 从这个名字认出来。面板里「正在等你的 AI… / 已经连上」两行由 `admin.js` 把卡片的 `data-stage` 抄到面板上、样式表切换，不另发请求。原来的三种手工配置收在 `details.aitp-agent-byhand` 里。重新生成时，没人用过的 `other` 钥匙作废（`connect()` 里那一行过滤），用过的留着。
  - **卡片数字拆分（0.8.4）**：`AITP_Agent::todo()` 多返回 `rule`（待修里只按规则就能修、不用 AI 的条数，同一条 SQL 里用 `quick_only_sql()` 数出来），`todo_text()` 在「翻错的 N 段」后面括号写明。
  - **AI 复查「需要人看」「参考」两档（0.8.4 第 2 期）**：开关存在状态里（`aitp_agent` 的 `review`，默认 0），卡片上的按钮「让我的 AI 也看这些 / 不用看这些了」→ `AITP_Admin_Agent::ajax()` 的 `agent_review` → `AITP_Agent::set_review()`。打开后 `hand()` 在「修确定是错的」「补没翻的」之后多一种活 `review`（试翻那 50 段里不发，`any()` 也跟着看）：`take_review()` 按 `review_sql()` 取体检表里 `state = open`、`tier` 是 b 或 ref 的条目（从新到旧，游标 `rlow`），逐条重新核对（行没变、不在认可名单、重查后不是 a 档、`unfit()` 认为 AI 能做），领活记录多带 `v = 1`，`render()` 给这类条目带上 `"current"`（网站现有译文）和一句提示。给 AI 的规则在 `AITP_Agent_Logic::RULES` 里加了一条（有 `current` 的：对就原样交回，不对才交自己的译文；这段说明有 2,000 字节上限的单元测试）。`submit()`：交回的和现有译文一样（`AITP_Agent_Logic::unchanged()`，不计空格和 `&amp;` 这类写法）→ 不评判、不写库，`AITP_Audit::accept_checked()` 把它记进认可名单（名单名「Checked by my AI, 日期」，一轮一个名单，专业工具「体检」页 `#aitp-accepted` 可整份撤回，撤回后体检结果回到 open）并把体检结果置 `accepted`，计数 `seen`，回给 AI 的结果里多 `found_right`；不一样 → 走原来的评判和写库（有备份，记 `fixed`）。`seen` 也算进「一次最多翻多少段」的上限。`todo()` 多返回 `unsure`（两档还开着的条数）和 `review`。
  - **串位旁边的短文字一起看（0.8.4 第 2 期）**：`AITP_Audit::flag_beside($t, $ids)` 把这些行前后 3 个 id 以内（`AITP_Audit_Logic::beside()`）、还没有任何体检记录、机器翻的（status = 1）、原文不超过 80 字的短文字（`short_text()`）记成 `near_misaligned`（参考档）。两处调用：① `submit()` 写库后的 `look_beside()`（开关开着时）——刚被 AI 换掉的条目里，复查后判错的、或原体检码带 `LENGTH_CODES`（too_short / too_long / sentences_missing）的，标它们的邻居，并把该语言的 `rlow` 游标清掉好让新标的被领走；邻居被判错又会带出它的邻居，一路找到译文对的地方为止；② 体检的 `scan_neighbors()`——只看以前被修掉（`state = fixed`）且带长度码或原来是 b / ref 档的条目；还开着的错条不在体检时标邻居（等它被换掉时由 ① 标），否则每条错都会平白多出最多 6 条「参考」。`scan_neighbors()` 算「密集的一串」时也把 `fixed` 的串位条目算进去，重跑体检不会把还没复查的邻居标记弄丢；`flag_beside()` 对上一轮体检留下的、只带 `near_misaligned` 的 open 记录会重记一次（否则体检收尾会把它们当成没再出现而删掉）。
  - **一两个词配一整句（0.8.4 第 2 期）**：`AITP_Audit_Logic::check_row()` 末尾加一条：原文 3～19 个字母、译文字母数超过 max(40, 5 × 按语言折算的原文长度) → `near_misaligned`（suspect，参考档，不会自动修）。校验器 `AITP_Validator::check()` 的长度检查从 20 个字母起算，这类标题以前查不出来；这条只加在体检里，没动校验器（新译文的评判不变）。
  - **同一句原文存了好几条（0.8.5）**：两个访客同时打开新页面时，TranslatePress 会把同一句原文存成两行，页面只显示其中一行（`OBJECT_K` 取先查到的那行，哪一行没有保证）。0.8.4 在一个真实站点上修完以后，页面上三个标题还是错的：AI 改对的是另一行。现在三处配合：① 体检 `AITP_Audit::scan_twins()`（`step()` 里 `shared` 之后单独一个阶段 `twins`，只查页面文字；每次最多取 400 组、到点就停，下一步从 `last_id` 接着做，一张表最多标 2 万组）按 `MD5(original)` 分组，同组有译文的行（状态 1、2，不算 `block_type = 2`）不止一条、译文不一样、其中有机器翻的 → 给每条机器行记 `twin_differs`（参考档，`TIER_REF_CODES`；`again()` 里算「别处查出来的」，逐行重查不会把它弄丢）。那一步因为数据库没答被跳过时，`finish()` 像保留 `shared_translation` 一样保留它们。② `take_review()` 领到带 `twin_differs` 的行，先用 `AITP_Audit::twin_rows()`（按原文逐字节相同；拆开的旧块 `block_type = 2` 哪一页都不显示，不算在组里）取同组的行，交给纯函数 `AITP_Agent_Logic::twin_choice()`：同组有人工译文（状态 2）→ 这一行直接换成人工那份（`write()`，记在 `rule`，不发给 AI；只是看有没有活的 `any()` 不写）；已经一样了 → 去掉这个代码；否则发给 AI，`note` 里写上另一份译文让它二选一或自己译。同一句原文一包里只发一行（`$sent`）：两行都发，AI 可能一行认可一行重翻，结果还是两份。③ `submit()` 写完以后 `sync_twins()`：这一包里刚定下来的行（AI 换掉的、原样交回被认可的；只管有体检记录的，不管新翻的）各自的同组机器行，译文不一样的都换成同一份——先 `twin_finding()` 给它补一条体检记录（备份行要带着，回滚后计数才对得上），再走 `write()`（先备份、进这一轮的批次、能随「全部撤销」退回），计进 `fixed`，另记 `twin`（卡片上多一行「修好的里面有 N 条是同一句话重复存的记录」）；已经一样的由 `AITP_Audit::twins_right()` 记进「我的 AI 看过没问题」名单、关掉它的体检记录（这样「短文字整批看」不会再发一遍）；其中源头那行是 AI 原样认可的，计进 `seen`。不动的：人工行、认可名单上的行、人标过「不是问题」的行（`AITP_Audit::dismissed()`，独立审查查出来的：原来会被盖掉）、拆开的旧块、同组有人工译文的整组（那由 ② 管）、站长还没看过试翻结果的时候（`trusted` 为 0）。回给 AI 的结果多一项 `same_text_rows_updated`。
  - **短文字整批看一遍（0.8.5）**：开关 `aitp_agent` 的 `short`（默认 0；打开时连 `review` 一起打开，关 `review` 时它也关），卡片按钮「让我的 AI 把短文字全部看一遍 / 不用看短文字了」→ `AITP_Admin_Agent::handle()` 的 `agent_short` → `AITP_Agent::set_short()`（打开时用 `AITP_Audit::short_count()` 数一遍要读多少行，最多数 8 秒，数不完就不显示数字）。`hand()` 在 `review` 之后多一种活 `short`：`take_short()` 每次让 `AITP_Audit::flag_short()` 从最新的行往下读 300 行（`SHORT_SQL`：机器翻的、有译文、原文不超过 240 字符；再用 `short_text()` 判是不是 80 字以内的短文字），其中没有任何体检记录、不在认可名单上的，记成 `short_unchecked`（参考档；上一次请求标完、没来得及存进度就断了的，也算标过，不会漏），然后清掉 `rlow` 让 `take_review()` 照常领走——所以认可、换掉、回滚、串位邻居这些全是 0.8.4 的原路，没有第二套。游标 `slow[语言]`、读完标记 `sfin[语言]`、进度 `short_n`（总数）/ `short_p`（读过的），新的一轮不清（`new_run()` 保留）；全部语言读完时 `nothing()` 把开关关掉、记 `short_end`。为什么边读边标而不是一次标完：一次标完体检表会多出几十万条「参考」。体检收尾 `finish()` 不删 `short_unchecked`（否则体检重跑会让读过的那 300 行没人看）；关开关时 `drop_short()` 删掉还没看的。`todo()` 多 `short`（还要读多少行）、`short_on`；`status` 的 `to_look_at.texts` 把它加上。
  - **0.8.5 的数据库版本**：`AITP_Schema::VERSION` 和 `RULES` 升到 14，不改表，只为升级后已经做完的体检在后台自己重做一遍（`twin_differs` 才会标出来）。翻译共 1,419 条。
  - **不再「留给人看」（0.8.5）**：站长多半看不懂小语种。① `take_review()` 遇到 AI 做不了的（`unfit()`：太长、结构化数据、网站存不下的标签）不再跳过了事，而是像 `take_fix()` 一样记进 `JOB_NO`，`todo()` 的 `unsure` 就不再把它算进「还剩」——以前卡片会一直写「还有 N 段，再对你的 AI 说一次开始」，AI 来了却领不到。② AI 重新翻了一遍、交回的和网站原有的一字不差、又过得了新译文的检查（以前记 `kept_old`、留给人）→ 现在算认可（`$seen`，进认可名单）。③ 卡片 `notes()`：`gave_up`（AI 试过几次没成的）写成「暂时保持原样」，带按钮「让我的 AI 再试一次」→ `agent_retry` → `AITP_Agent::retry()`（删掉 `JOB_NO` 里带 `tried` 的、`gave_up` 清零、从头找）；AI 做不了的另起一行「不交给 AI、保持原样」（`not_for_ai()` = `JOB_NO` 总数 − `gave_up`）。回给 AI 的 `left_for_a_person` 改名 `kept_as_they_are`；改动清单里「留给你看：」改成「保持原样：」；体检页的档名「需要人看」改成「拿不准」（代码里还是 `TIER_B`）。
  - **短文字这一遍的误叫停（0.8.7）**：`AITP_Agent::hand()` 把这一包已有的条目 `$found` 传给 `take_review()` / `take_short()`（参数 `$have`），同一行、同一句原文不会在一包里出现两次；任务表登记数不够且数据库没报错时走 `AITP_Agent::noted()`：别的包已登记的拿掉、继续发包（日志 `agent_twice`），哪儿都没登记上的才 `halt()`。测试：`dev/e2e/agent-edge.php` 的 `short_lots`、`noted_twice`（场景组 `agentedge`）。
  - **连接话术里写明用哪个模型（0.8.6）**：`AITP_Agent::paste_text()` 第二段加了一句「模型和思考深度」：ChatGPT / Codex 用 GPT-Sol 最新版、Claude 用 Sonnet 最新版，思考深度都选「高」；AI 自己能切就切，切不了就用一句话告诉站长在哪里选，然后照常开工（不卡住站长）。面板 `AITP_Admin_Agent::steps()` 在「复制这段话」下面的第二条提示里给站长写了同样的建议。插件本身管不到对方用什么模型，只能写在话里。不改表、不改接口；「我想自己填配置」那条老路没加这句话。场景测试 `text_names_the_model`。
  - 改样子以后要看的：首页三种（3 步设置、平时、连接我的 AI）、自己的 AI 卡片 8 个阶段（`dev/e2e/ui-state.php <阶段>` 摆出来，只在测试台用）、七个专业工具页签、手机宽度、只用键盘走一遍（页签和按钮要有蓝色焦点框）。

## 3. 主要调用链

**一次页面翻译**（A、E）：TP `process_strings`（`class-translation-render.php` 2051-2284）或 gettext 队列（`class-gettext-manager.php` 571-664，shutdown 优先级 100）→ `TRP_Machine_Translator::translate()`（去重、`should_translate_string` 跳过、加锁认领、占位）→ `AITP_TP_Engine::translate_array()`（`time_budget(get_machine_translation_lock_timeout())`，tp-engine.php:40）→ `AITP_Plugin::translator()->translate()`：退避/缓存 → `Segmenter::split` → 每轮 `Batcher::build` → `Protocol::user_payload` + `Provider::build_request` → `Transport::send` → `Provider::parse_response`（不支持则 `downgrade` + `Caps_Store::set`）→ `Protocol::parse` → 每条 `Validator::check` → 整批判断 → `accept_or_retry` → 拼回 → `Failure_Store` / `Review_Store` / `Cache_Store` / `Log` → 返回键值译文（没返回的键 TP 记状态 0）→ 触发 `aitp_translated_batch` → TP 后处理（`restore_translation_quotes`、`restore_punctuation_patterns`、`trp_sanitize_string`）→ `trp_allow_string_saving`（journal `on_save`）→ 写库 → `release_locks`（续期 50 秒）。

**页面列表**（B，0.7.0）：保存设置 / 「重新生成」→ `AITP_Queue::sync_start()` → cron `aitp_queue_sync_tick`（锁 `aitp_queue_sync_lock`）→ `sync_step()` 按类型分段（文章按 ID 每次 200 个）→ `insert_pages()` → 最后一步删掉本轮没见到的 `origin='site'` 行和已完成的 `repair` 行。

**队列一次推进**（B）：cron `aitp_queue_tick` 或 AJAX `aitp_queue_step` 或 CLI → `AITP_Queue::run()` → `next_item(scope)`（有指定页面时只取 `origin='target'`） → `process()` → `visit()`（`wp_remote_get` 签名访问，URL 带 `aitp_nc`）→ 页面端 `maybe_warm()`（plugins_loaded@1）验签 → TP 渲染 → `aitp_translated_batch` → `collect()` → shutdown `save_report()`（transient）→ 发送端读回报（含 TP 锁住跳过的条数 `locked`）→ `Queue_Logic::decide()`（`revisit()` = TP 锁时间 + 5 秒）→ 指定页面判完成前 `Pagemap::check()` 再核一遍 → 更新行 → `Cache_Purge::urls()`。

**页面映射一次访问**（B）：后台或 CLI → `Pagemap::start(plan)` → cron `aitp_map_tick` 或 AJAX `aitp_map_step` → `map_one()` → `Queue::visit(map=true)` → `Queue::map_strings()`（挂 `trp_translateable_information`，只读）→ 写 `aitp_pagemap` / `aitp_pagestr`；修复时 `pages_of_rows()` → `Queue::requeue_urls()`。

**体检**（C）：`start_scan` → `step`/`tick`（cron `aitp_audit_tick`）→ `scan_shared` → `scan_chunk`（→ `Audit_Logic::check_row`、`originals_elsewhere`、`native_identical`）→ `scan_neighbors` → `record` → `finish`；AI 复核走 `ai_check` → `Pair_Checker::check` → provider/transport/quota/breaker → `Protocol::parse` → `Audit_Logic::verdict`。

**修复一批**（C）：`repair` → `repair_blocker()`（没选本引擎 / 自动翻译关 / 没配接口 / 接口暂停 → 一行都不改）→ `write_lock` → `repair_locked` → `rows`/`accepted`/`row_pages`（→ `meta_posts`/`post_page`/`Pagemap::pages_of_rows`，每行最多 20 页）→ 暂停中的语言跳过 → `Audit_Logic::reset_block`/`visit_pages` → `tp_kept` 跳过 → `save_batch(running)`（`AITP_Batches`）→ 写 `aitp_repair` 备份 → UPDATE TP（`id=? AND status=1 AND BINARY translated=旧值`）→ 发现标 `fixed` → `Failures::clear` → 同原文的其它机翻行一起备份改回（`same_original_rows`，人工 / 已验收 / 未翻的不动）→ `cover_pages` → `Queue::requeue_urls`/`requeue_lang` → `save_batch(done)`（含 `visit`、`group`、`wide`）→ `Cache_Purge::urls`（`wide` 时 `site()`，自动修复改为运行结束时清）。没改成一行时删掉空批次。之后「只翻这批页面」→ `visit_batch` → `Queue::start_pages`。

**回滚**（C）：`rollback($batch, opts)` → `rollback_locked` →（`only_bad` 时 `batch_check(判不记)` + `Audit_Logic::only_bad` 挑行）→ `newer_batches`/`restore_block` → 已验收的跳过 → UPDATE TP（含 `original_id`）→ 标记备份行 → 发现重新打开 → `Journal::rolled_back` → `save_batch`（`rolled_back` 或 `partial_rollback`）→ `Cache_Purge::urls`（`wide` 时 `site()`）。按时间：`rollback_since` → `AITP_Batches::since` → 从新到旧逐批 `rollback(site_purge_later)` → 最后清一次全站缓存。

**自动修复一轮**（C）：点启动只排任务（`start()`，不在表单请求里改数据）→ cron `aitp_autofix_tick` 或 AJAX `aitp_autofix_step` → `Autofix::step` → `blocker`/熔断器 →（`mapping` 时 `map_next` → `Pagemap::map_one` 只读）→ `begin_batch`（→ `Batches::auto_unjudged` 有孤儿批次就 `take_on` → `Audit::autofix_pick`（`unmapped` 语言先 `Pagemap::sample_plan` 读样本页，每种语言每次一次）→ 没行可修且有不知道页面的行 → 每种语言 `Pagemap::likely_plan` 猜页面、`begin_mapping` 只读读一遍再挑，猜不出更多才停 `no_page` → `visit_check`（`Queue::visit` 只读；页面已删就 `Pagemap::mark_gone` 换下一个，最多 5 个）→ `Audit::repair(auto, site_purge_later)` → `take_on` → `Audit::batch_urls`）→ `visit_next`（`Queue::visit` → `Autofix_Logic::visit_stop` → `Cache_Purge::urls`，累计访问秒数）→ `end_pass`（`batch_check(false)` → `after_pass`（`stalls`）→ `batch_check(true)` → `judge` → `tag_batch`）→ 停止或完成时 `end_run()`（有 `wide` 批次清一次全站缓存）。

**测试记录**（C）：引擎 → `Journal::translated($lang)`；TP 保存 → `on_save`（`trp_allow_string_saving`）→ `record` → `insert`；gettext 走 `on_gettext_queue` / `finish_gettext`；撤销 `undo` → `undo_blocker` → `Audit::write_lock` → `mark_legacy_rollbacks` → `undo_one`（UPDATE TP）。

**清缓存**（B）：`Queue::process` 或修复/回滚 → `Cache_Purge::urls()` → ≤5 个立即 `purge_now`，否则存列表（表 `aitp_tasks`，job `purge`）后 cron `aitp_purge_tick` 分批；LiteSpeed 有头部大小保护（每请求 ≤30 标签，超过 200 个整站清一次）；没有能按网址清的缓存时只触发 `aitp_purge_urls` 动作、不存列表。后台页打开时 `Cache_Purge::tick(3)`。

**站点地图：一次子地图请求**：Yoast 生成子地图 → `wpseo_enable_xml_sitemap_transient_caching`（`dynamic_xml()`：本次不用 Yoast 的 XML 缓存）→ `wpseo_sitemap_urlset`（`begin()`：算出本文件地址；同步模式读出全部有效记录 `Store::dates()`）→ 每个网址 SEO Pack 触发 `trp_xml_sitemap_output_for_url`（`fragment()` → `Sitemap_Logic::fragment()`：`scan()` 快读或 `read()` 用 DOM 读，认出各语言 `<url>`，同步模式替换 `<lastmod>`）→ `wpseo_sitemap_http_headers`（`finish()` → `Store::observe()`：网址清单和上次一样就不写库）。索引：`wpseo_sitemap_index_links`（`index()` → `Sitemap_Logic::index_date()`）。`AITP_Sitemap::owner()` 为假时 5 个回调全部原样返回。

**站点地图：登记**：后台表单 / CSV / `wp aitp sitemap import` / `aitp_sitemap_record()` / 自动登记 → `AITP_Sitemap::record($rows, $source, $dry_run, $token)` → `Store::review()`（`Sitemap_Logic::rows()` 校验 → `routes_of()` 对网址 → `follow()` 判先后）→ `Store::record()`（事务内再查一遍，`token` 对不上就拒绝）→ 同步模式 `refresh()` 更新子地图的 `touched`。

**站点地图：修复后自动登记**：自动修复 `end_pass()` 触发 `aitp_repair_checked`，或手工批次由 `Sitemap_Feed::sweep()`（跟着 `aitp_queue_tick`，最多 5 分钟一次；看批次的 `urls` 在队列里是否都回访过）→ `Sitemap_Feed::feed($batch)` → `AITP_Audit::batch_changes()`（`batch_check(判不记)` + 备份里的旧译文 + `content_pages()`：TP 记在哪篇文章正文里，不看页面映射）→ `Sitemap_Feed_Logic::records()`（每页每语言一条）→ 先剔掉不在地图里的 → `AITP_Sitemap::record()` → `tag_batch(['sitemap' => …])`，失败的进 `aitp_tasks`。整批回滚 `rollback_locked()` 触发 `aitp_repair_rolled_back` → `on_rollback()` →（批次记录里记的登记批次 + `Store::batches_for()` 按证据编号找到的）→ `AITP_Sitemap::undo()`。

**自己的 AI：领活和交活**（0.8.0）：用户电脑上的 Codex / Claude Code → `POST /wp-json/aitp/v1/mcp` → `Agent_API::handle()` → `Agent_Logic::rpc()`（协议、参数）→ `AITP_Agent::call()`（`auth()` 看钥匙和连接人还是不是管理员；`aitp_agent_lock` 保证一次只处理一个；开头先 `settle()`，把上次中途死掉、没来得及记数的补上）→ `next`：`gate()`（暂停 / 等人看 / 撤销中 / 「全部修好」在跑 → 说明原因，不发）→ `by_rule()`（点过「继续」后，规则能修的先修）→ `hand()`：先退回来的和没人交的（`waiting()`）→ 确定翻错的（`take_fix()`）→ 没译文的 → 记进 `aitp_tasks`（`agent`，30 分钟没交自动放回）；`submit`：对编号 → `clean()` → `Agent_Logic::judge()`（`Validator::check()` + `Audit_Logic::check_row()`）→ `write()`（写锁 → 备份 → 带条件 UPDATE → 发现标成修好）→ 直接带上下一包。

**自己的 AI：撤销**（0.8.0）：首页「全部撤销」→ `undo_start()`（收回所有领出去的）→ 首页每秒一次或命令行 `undo_step()` → 逐批 `Audit::rollback()`；还在等别的批次的那几段（`Audit::comes_again()`），轮到那个批次还原后再来一次 → 清一次全站缓存。页面关掉了，由 `purge_tick()`（定时任务 `aitp_agent_purge`）接着做。在别处撤销（体检页、命令行、「全部修好」的撤销）：`Audit::rollback()` 先 `AITP_Agent::hold()` 让 AI 暂停，还原完 `rolled_back()` 按备份表把数减回去（`recount()`）、下次从头找。

**设置保存**（B、D）：设置表单 `options.php`（组 `aitp`）→ `AITP_Settings::sanitize()`（数值上下限、https 地址校验、Key 加密、保护格式/术语表校验）→ 保存时清熔断器（D16 注：不清 `aitp_caps`）；TP 自己保存自动翻译设置时 → `trp_machine_translation_sanitize_settings` → `AITP_Plugin::keep_other_engine_settings()`（PHP_INT_MAX）保住其它引擎的键；连接测试走 `admin_post_aitp_test` → `handle_test()`，结果存 transient `aitp_test_<uid>`。

## 4. 与 TranslatePress 的接触点表（按风险排序；旧版顺序 2.6.9 / 2.9.24 / 3.0 / 3.2.4 / 3.3.4 / 3.3.5+）

| # | TP 钩子/类/表 | 我们的文件 | 用法是否一致 | 旧版 | 失败方式 |
|---|---|---|---|---|---|
| 1 | `get_machine_translation_lock_timeout()` | tp-engine.php:40 | 一致 | ✗✗✗✗✗✓ | 致命错误（B01=E01） |
| 2 | 锁/认领/`release_locks` 续期 | queue-logic `decide()` 依赖其语义 | 不一致：续期覆盖我们没返回的串 | 3.3.5 起 | 页面误判 done（B03=E02） |
| 3 | `should_translate_string` 跳过后原样存 | audit `tp_skips()`（反射调 TP 自己的私有方法） | 0.7.0 第 3 批起一致：体检不报、修复不改、测试记录不记 | 各版规则略不同（用它自己的） | 方法不存在时跳过这项判断 |
| 4 | `restore_translation_quotes` / `restore_punctuation_patterns` 及关闭过滤器 | plugin（未处理） | 没关 | 3.2.4 起 | 静默改写译文（E04） |
| 5 | `trp_machine_translator_is_available` | queue.php 841-912 | 一致 | ✗✗✓✓✓✓ | 2.x 映射访问真机翻 |
| 6 | `trp_allow_string_saving`（3 参） | queue.php、journal `on_save` | 一致 | ✗✗✓✓✓✓ | 2.x 静默失效（C08） |
| 7 | gettext 机翻队列、`trp_gettext_allow_machine_translation`（5 参） | journal `on_gettext_queue`/`finish_gettext` | 一致；内容保护不足 | 全部 ✓ | 日期/ltr 被翻（A10=E06） |
| 8 | gettext 表 `plural_form` / `original_plural` | audit.php 115-125 | 漏列 | ✓ | 复数误报（C17=E05） |
| 9 | `get_chunk_size()`、`trp_machine_translation_time_budget` | plugin、queue | 一致 | ✗✗✗✓✓✓ | 静默不生效 |
| 10 | 计数器 `increase_counter_with_value` / `get_current_counter` / `count_machine_translated_characters`（选项 `trp_machine_translation_counter`） | wp-stores `AITP_TP_Quota`、admin 状态页 | 一致；状态页绕过日期重置 | 2.6.9 ✗，其余 ✓ | 退回内存配额（E10） |
| 11 | `test_request()`、`get_api_key()`、`check_api_key_validity()` | tp-engine | `test_request` 返回空数组 | ✓ | 测试按钮永远成功（D04=E08） |
| 12 | `trp_machine_translation_engines`、`trp_automatic_translation_engines_classes`、`get_active_engine` | plugin（plugins_loaded 优先级 30） | 一致 | ✓ | 类缺失时退回 `TRP_MTAPI_Machine_Translator`（B15） |
| 13 | `trp_machine_translation_sanitize_settings` | plugin `keep_other_engine_settings`（PHP_INT_MAX） | 一致 | ✓ | 无 |
| 14 | `trp_machine_translation_extra_settings_middle` | admin `tp_status_card()` | 一致 | ✓ | 无 |
| 15 | `trp_translateable_information` + transient `processed_original_string_meta_post_id_for_` | queue.php 937-967 | 一致 | ✓ | 无 |
| 16 | 表名 `get_table_name`、`get_gettext_table_name`、`get_table_name_for_original_meta`、`get_table_name_for_gettext_original_strings` | pagemap、audit.php 63-88 | 一致 | ✓ | 无 |
| 17 | `get_language_names`、`get_url_for_language`、语言表（`translation-languages` / `publish-languages`） | queue `tp_languages()`、pagemap | 未发布语言匿名不可见 | ✓ | B02 |
| 18 | `trp_sanitize_string`（kses） | TP 保存时执行，在我们之后 | — | ✓ | 可能剥标签（E04） |
| 19 | 「优化数据库」「删除条目」清理（`class-regular-delete.php`、`class-upgrade.php`、`class-failed-translations-cleanup.php`） | 无（批次依赖行 id） | — | ✓ | 回滚找不到行（E11） |
| 20 | RTL：`<html lang>`、`custom-language.php`、WP 语言包（`class-settings.php:369` 下载） | 无 | — | ✓ | 阿语 LTR（E07） |
| 21 | 网址（slug）翻译表（付费插件） | 无 | 未验证 | — | 不在修复范围（E14） |
| 22 | 邮件、AJAX/JSON/REST 响应的 `translate_page`；`wp_mail` | 无 | — | ✓ | 走机翻与时间预算（E13） |
| 23 | TP 数据表 `trp_dictionary_*`（状态 0/1/2/3、`original_id`）、`trp_gettext_*`、`trp_original_strings`、`trp_original_meta`、`trp_gettext_original_strings`；`post_parent_id` meta | audit（读写，仅 UPDATE 4 处：修复、回滚、回滚 original_id、撤销）、pagemap、journal | 代码不直接 INSERT/DELETE TP 表 | ✓ | — |
| 24 | 选项 `trp_machine_translation_settings`（含 `machine_translation_limit` 默认 1,000,000、block-crawlers） | settings、admin、D02 建议的快照对象 | — | ✓ | — |

## 5. 数据表与选项键清单

**表**（`$wpdb->prefix . 'aitp_' . 名` ；`AITP_Schema::VERSION = '12'`，对应选项 `aitp_db_version`；9～12 没改表，只让更新后重查一遍（12 是 0.8.0：网址和标签比得更准）。**改了体检规则，`VERSION` 和 `RULES` 两个都要加一**：从比 `RULES` 旧的版本升上来才会自动重查）

| 表 | 用途与关键列 |
|---|---|
| `cache` | 译文缓存：`ckey`(PK)、`target_locale`、`translation`、`created_at` |
| `failures` | 逐条失败：`fkey`(PK)、`source_locale`、`target_locale`、`reason`、`excerpt`、`attempts`、`next_retry_at` |
| `review` | 待复核：`original_hash`+`target_locale`+`translation_hash` 唯一、`flags`、`saved`、`status` |
| `log` | 请求日志：`level`、`event`、`target_locale`、`data` |
| `queue` | 补翻队列：`ukey`、`source_url`、`url`、`lang`、`object_type/id`、`priority`、`status`、`next_at`、`visits`、`attempts`、`passes`、`note`、`translated`、`chars`、`seen`、`origin`（site / repair / target，0.7.0）、`batch`（0.7.0） |
| `audit` | 体检发现：`kind`+`lang`+`row_id` 唯一、`severity`、`codes`、`details`、`source`、`scan`、`ai`、`state`、`batch`、`tier`（0.7.0：a 确定是错的 / b 需要人看 / ref 参考；索引 `state_tier`） |
| `repair` | 修复备份：`batch`、`kind`、`lang`、`row_id`、`finding_id`、`original`、`translated`、`status`、`original_id`、`exact`、`restored` |
| `protect` | 已验收清单：`kind`+`lang`+`row_id`+`translated_hash` 唯一、`label` |
| `pagemap` | 页面映射：`ukey`、`url`、`source_url`、`lang`、`object_type/id`、`http`、`strings`、`found`、`unknown`、`note`、`mapped_at` |
| `pagestr` | 页面↔词典行：`page_id`+`row_id`（PK）、`lang` |
| `tasks` | 后台任务待办（0.7.0）：`job`+`ukey` 唯一、`data`（页面映射计划是 JSON，清缓存是网址） |
| `batches` | 修复批次记录（0.7.0）：`id`（批次号，毫秒时间）PK、`state`、`auto`、`info`（JSON）、`created_at`、`updated_at`；索引 `auto_state` |
| `journal` | 测试记录：`session`、`kind`、`lang`、`row_id`、`original`、`prev_translated`、`prev_status` 等 |

**选项**（`AITP_Schema::uninstall()` 清单）：`aitp_recheck`（更新后待重查）、`aitp_purge_whole`、`aitp_month_cut`、`aitp_settings`、`aitp_db_version`、`aitp_breaker`、`aitp_caps`、`aitp_notice`、`aitp_queue_settings`、`aitp_queue_state`、`aitp_queue_lock`、`aitp_audit_state`、`aitp_audit_lock`、`aitp_audit_settings`、`aitp_repair_batches`（0.7.0 起只读：升级时复制进表 `aitp_batches`，留给回退旧版用）、`aitp_autofix_settings`、`aitp_autofix_state`、`aitp_autofix_lock`、`aitp_map_state`、`aitp_map_lock`、`aitp_journal_state`、`aitp_purge_list`（0.7.0 起只剩 `dropped`、`ls_done`）、`aitp_audit_actions`、`aitp_write_lock`、`aitp_queue_sync`（0.7.0）、`aitp_queue_sync_lock`（0.7.0）、`aitp_usage`；第 4 批（首页）：`aitp_onboarding`（3 步走到哪）、`aitp_home_test`（试翻结果）、`aitp_selfcheck`（上线前检查结果）、`aitp_switch_backup`（切换前的 TP 设置，最近 3 份）、`aitp_switched`、`aitp_mt_paused`（停用时暂停了自动翻译）、`aitp_fixall`（「全部修好」这一次：开始时间、阶段、修好和没修好的段数、CDN）；设置里新增 `rtl_fallback`、`prices`；0.8.0：`aitp_agent`（这一轮：阶段、计数、批次、每种语言找到哪了）、`aitp_agent_keys`（连着的工具：钥匙的 SHA-256、谁连的、什么时候用过）、`aitp_agent_todo`（没译文的段数，分步数出来的）、锁 `aitp_agent_lock`、`aitp_agent_count`，设置里新增 `own_ai`（默认开）。锁选项的值是 `到期|令牌|谁|开始时间`（0.7.0，`AITP_Lock`）。

**站点地图的表和选项**（沿用独立插件的名字，不带 `aitp_` 前缀，不在 `AITP_Schema` 的版本管理里）：表 `amss_maps`（见过的子地图；`map_id='control'` 那一行的 `signature` 是模式，`1` = 同步）、`amss_routes`（各子地图里的译文网址）、`amss_events`（验收记录，`revoked` 非 0 = 已撤销）、`amss_events_bak1`（老表升级前的副本，有才有）；选项 `amss_schema`（`2`）、`aitp_sitemap`（off / auto / install_error / purge / origin / taken）、`aitp_sitemap_sources`（批次从哪来，最多 500 个）、`aitp_sitemap_scan`（读子地图的进度）。卸载时只删 `aitp_sitemap*`；`amss_*` 默认保留，页签里勾了「一并删除」且独立插件没在运行才删。

**transient**：`aitp_sm_plan_<uid>`（待确认的导入预览，15 分钟）、`aitp_sm_form_<uid>`（手工登记被拒后保留已填的网址、语言、时间、凭据 10 分钟，两段正文不留）、`aitp_sm_err`（桥接出错 10 分钟只记一次日志）、`aitp_sm_sweep`、`aitp_flash_<uid>`、`aitp_test_<uid>`、`aitp_used_<nonce>`（一次性表单）、`aitp_warm_*`（队列签名请求/回报，B 路另称 `save_report` 的 transient）、签名 nonce 防重放 transient、`aitp_agent_badkey`（有工具拿着用过的旧钥匙来，首页提示重新连接，1 小时；编造的钥匙不提示）；site transient `aitp_github_release`。卸载时按 `_transient_aitp_%` 前缀整体清。

**cron**：`aitp_daily`（本插件每日清理）、`aitp_queue_tick`、`aitp_audit_tick`、`aitp_autofix_tick`、`aitp_map_tick`、`aitp_purge_tick`、`aitp_queue_sync_tick`（0.7.0）、`aitp_purge_whole`（0.7.0，只能整站清的缓存）、`aitp_month_cut`（0.7.0，一次性：每月上限到了，把重置后还没翻的行放回）、`aitp_agent_purge`（0.8.0，一次性：AI 停手后清缓存、把做完的批次报给站点地图、接着做没做完的撤销）（后几个用 `AITP_Queue::SCHEDULE`）。

**插件自有钩子**：动作 `aitp_purge_cloudflare`（让 Cloudflare 官方插件整站清一次）、`aitp_repair_checked`（自动修复判定完一批）、`aitp_repair_rolled_back`（一批回滚完，第二个参数是否整批）、`aitp_translated_batch`（tp-engine.php:53）、`aitp_engine_unavailable`（0.7.0，引擎没配好时）、`aitp_purge_urls`（无识别缓存时）；过滤器 `aitp_queue_request`（queue.php:753）、`aitp_github_updates`。

**常量**：`AITP_SITEMAP_OFF`（站点地图同步整个不启动）、`AITP_FILE`、`AITP_ALLOW_INSECURE_ENDPOINT`（允许非 https 接口地址）、`AITP_LOOPBACK_AUTH`（0.7.0，`用户:密码`，站点有 HTTP 基本认证时内部访问带上）。

**后台动作**（D）：admin-post `aitp_test`、`aitp_reset_breaker`、`aitp_clear_failures`、`aitp_review`、`aitp_export_review`、`aitp_export_log`、`aitp_queue`、`aitp_audit`、`aitp_audit_backup`、`aitp_pages`、`aitp_pages_download`、`aitp_sitemap`、`aitp_sitemap_download`；AJAX `aitp_queue_step`、`aitp_audit_step`、`aitp_autofix_step`、`aitp_map_step`、`aitp_sitemap_read`。每个都先查 `manage_options` 再查各自的 nonce。「自己的 AI」没有新开入口，走首页的 `aitp_home`（`do` = `agent_go` / `agent_pause` / `agent_limit` / `agent_off` / `agent_undo` / `agent_csv`；AJAX `agent_connect` / `agent_step`）。唯一对外的接口是 `aitp/v1/mcp`，靠专用钥匙，见第 9 节。

## 6. 与 HHG 的边界

- 本插件不读写 HHG 的任何选项和表。HHG 与本插件可以同时装，但 TP 一次只用一个引擎。
- OKAY 站点的阿语 `dir="rtl"`、日语页眉 CSS 在原维护方的 HHG 修复版里，不属于本插件。

## 7. 0.7.0 变更记录

（每批完成后在这里追加：改了哪些文件、新增了哪些入口和选项键。）

### 第 1 批 接口与校验（2026-11-14）

- **providers**：`AITP_Provider::classify_error()` 重写（`BILLING_HARD` / `MODERATION` / `MODEL_MISSING`），新增 `output_limit()`、结果里的 `max_out`；`detect_unsupported()` 先认输出上限；`seconds()` 认 HTTP 日期。OpenAI：`may_think()`、智谱 `thinking`、`effort_minimal` → `low`、可见输出不含推理 token、deepseek-reasoner 预留 8192。Gemini：`*-latest` 别名按思考模型预留。
- **core/translator**：轮次循环重写——`split()` 整批对半拆（`MAX_SPLIT_PASSES`）、`give_up()` 单条放弃、`repeated_ids()` 撞车单问、`learn_thinking()`、`fixed_translation()`（日期格式、ltr/rtl）；新依赖 `usage`（`AITP_Usage_Store`）。
- **core/breaker**：按语言暂停 `locales`、`held_locales()`、`allow($locale)` / `success($locale)`，3 种语言同时暂停才全站暂停。
- **core/protocol**：去 `<think>`、`embedded_object()`、数字 id 转字符串。
- **core/validator / text / languages / claims / segmenter**：繁简与日韩文字检查（`wrong_script` / `no_kana`）、非英语源语言、`fold()` 比较、CJK 单位与印度分组、新句号、约 45 种语言和 `alias()`、英语目标的说法表、`$shortcodes` 只保护已注册短代码。
- **wp**：`AITP_Plugin::tp_supported()`（`MIN_TP`）、`disable_tp_rewrite()`、`remember_shortcodes()`；`AITP_WP_Usage`（选项 `aitp_usage`）；`AITP_WP_Caps::clear()`（保存设置、测试连接时）；引擎里 `method_exists` 兜底和语言别名；状态页加「暂停中的语言」和 7 天 Token 用量；12 个新原因标签。
- **新文件**：`tests/unit/test-v070-interfaces.php`、`dev/tools/i18n.php`。
- **新选项键**：`aitp_usage`（卸载时删除）。

### 第 2 批 队列与长文（2026-11-14）

- **「真的翻完了」**（B03/E02）：`Queue_Logic::decide()` 多一个参数 `$revisit`；TP 因为别的请求锁着字符串而没发引擎（`locked` > 0）不再算完成，55 秒（TP 锁 50 秒 + 5）后再来；有进展也是 55 秒后回访，不再马上访问。`SYSTEMIC` 加 `not_configured`、`tp_limit`，去掉 `refused`（一种语言被拒不停整个队列）。`AITP_TP_Engine` 没配好时触发 `aitp_engine_unavailable`。
- **指定页面**（B04）：后台「指定页面」框和 `wp aitp queue target|check`。`start_target()` 把行标 `origin='target'`、优先级最高，队列切到只跑这些（`scope`），全部完成后回到原来的状态；判完成前用 `Pagemap::check()` 只读再核一遍，还有没译的退回待处理，最多 5 轮（`TARGET_PASSES`）后标部分完成（note `left`）。「查还剩哪些没译」逐条列出原文和失败原因。
- **长文按段记进度**（A16）：拆段后每段译好先写缓存（键含前后段），下次只发没译完的段；整篇拼好或彻底失败后删掉段缓存。缓存里的段也照常校验。
- **访客等待**（D11/A22）：默认 `time_budget` 25 → 10 秒（队列内部访问用「每页秒数」）；剩余时间少时每批变小；被本次调用自己的截止时间截断的超时记 `deferred`，不计熔断、不拆批、不记单条失败。
- **大站页面列表分步**（B06/B08）：`sync_start()` / `sync_step()` / cron `aitp_queue_sync_tick`，文章按 ID 每次 200；Woo 购物车/结账/我的账户不收；只用已发布的语言（`published_languages()`）；额外页面统一成本站写法，别的站点的地址列出来提示。
- **更多缓存**（B07/C05、B09）：新增 SiteGround、Cache Enabler、Nginx Helper、Varnish HTTP Purge、WP Fastest Cache、WP-Optimize、Hummingbird 按网址清；Breeze、Cloudflare、Kinsta、WP Engine 只能整站清，只识别提示。原写法和 `%XX` 大写写法都清。
- **锁**（D14/D21、D15）：新类 `AITP_Lock`，队列、页面映射、体检、自动修复、写入锁全部换用。页面映射计划和清缓存列表从大选项挪进新表 `aitp_tasks`（`AITP_Tasks`）。
- **内部访问自检**（B05）：`loopback_test()`（开始前、「自检」按钮、`wp aitp queue selftest`），结果存 transient `aitp_loopback`；常量 `AITP_LOOPBACK_AUTH` 或收到的基本认证会带上；重定向记下目标地址并给出原因提示。
- **其它**：`heal_cron()`（启用、每日、后台打开时补回丢失的定时任务）；概况页「预计还要多久」（`estimate()`）；CLI `run` 空闲时等待而不是退出。
- **审查后补的**：LiteSpeed 每请求 30 个标签按两种写法合计算；保存设置会从头重建正在生成的页面列表；指定页面跑着时点「开始」= 做完接着跑整站，跑完不续时按暂停处理（清定时任务）；指定页面 5 轮后间隔递增；转发的基本认证只发给本站主机；`upgrade_to_7()` 把旧的序列化写入锁改成新格式；版本号在升级步骤之后写（`install()` 不再写，启用时 `install()` + `maybe_upgrade()`）；分类阶段用 term_id 游标；翻译器按并发数一波一波发，一波里有整个账号被拒（密钥、账单、限流、模型不存在，`ACCOUNT_REFUSED`）就不发后面的波；「指定页面」两个按钮在没填地址时报错（`plan()` 把空列表当整站）；宽表格在窄屏横向滚动。
- **表结构 7**：`aitp_queue` 加 `origin`、`batch` 列和 `origin` 索引；新表 `aitp_tasks`。`upgrade_to_7()` 把旧选项里的待办搬进新表、`note='repair'` 的行标 `origin='repair'`、`time_budget` 25 改 10。只加不删，TP 的表不动。
- **新文件**：`includes/wp/class-aitp-lock.php`、`includes/wp/class-aitp-tasks.php`、`tests/unit/test-v070-queue.php`。
- **新选项键**：`aitp_queue_sync`、`aitp_queue_sync_lock`；transient `aitp_loopback`（卸载时都删除）。

### 第 3 批 修复重做（2026-11-15）

- **分档**（C10）：`Audit_Logic::TIER_A_CODES` 里的代码（空、存成英文、截短、缺句、链接 / 占位符 / 标记坏了等）是「确定是错的」（a）；`structured_broken`、其它代码和以后新增的代码是「需要人看」（b）；`near_misaligned`、`twin_differs`、`short_unchecked`（0.8.5）是「参考」（ref，不算待处理）；「需要人看」这一档 0.8.5 起界面上叫「拿不准」。`record()` 写 `tier`；`tier_sql()` 给升级时补旧发现。「全部改回」和自动修复只碰 a。真实数据核对：4,220 条好译文 1 条进 a，933 条坏译文 874 条进 a。
- **错位只看密集段**（C09）：`neighbor_ranges()` 加最小密度；`scan_neighbors()` 要求这一段错误密度是平均的 4 倍且至少 3 条；`SHIFT_CODES` 只留像错位的 5 个代码（变短、变长、缺句、没翻译、缺保护词；变长是 e2e 发现后补的：邻行译文变长变短机会一样）。
- **同原文成组**（C01）：`repair_locked()` 用 `same_original_rows()` 找同表同原文的其它行，状态 1、不在已验收清单上的一起备份改回（备份行 `finding_id` 为它自己的发现或 0）；`$done` 防重复。复查时没翻的行如果同原文另一行已翻好，算 `duplicate`（计入 ok）。
- **修复前检查**（C03/C12）：`repair_blocker()`（没选本引擎、自动翻译关、没配接口、接口暂停）→ 一行都不改，结果里 `blocked`；按语言暂停的语言跳过（`language_paused`）。没改成任何一行时删掉空的「运行中」批次（C14）。
- **复查分类和判定**（C02）：`batch_check()` 分 ok / wrong / english / refused（失败表里有这句）/ left / duplicate / manual / gone；`judge()` 失败率 = (wrong + refused) / (reset − manual − gone − left)，left 过半判 `many_left`；`after_pass()` 连续 2 轮没进展、10 轮或访问满 30 分钟才判定。
- **孤儿批次**（C06）：`repair()` 带 `auto` 时批次记录一开始就标自动；`begin_batch()` 先用 `Batches::auto_unjudged()` 接手没判定的自动批次。
- **按需找页面**（D40）：`autofix_pick()` 报 `unmapped`（大部分错误行不知道页面的语言）→ `Pagemap::sample_plan()`（首页 + 每种文章类型 / 分类法 2 页，最多 24 页，跳过 7 天内读过的）→ 自动修复 `mapping` 阶段逐页 `map_one()`。已知页面上的都修完后再走一次 `mapping`（`why` = `search`），读 `Pagemap::likely_plan()` 猜的页面，见本节末尾「测试站完整演练后改的」第 8 条。命令行 `wp aitp map start --sample --languages=xx`。
- **已验收不回滚**（C07）：`rollback_locked()` 和测试记录 `undo_one()`（`row_accepted()`）都跳过当前译文在已验收清单上的行。
- **每行页数上限**（C11）：`pages_of_rows()` 先数再取，每行最多 20 页，超过的报 `wide`；`Cache_Purge::site()` 整站清一次（手动修复 / 回滚当场清，自动修复运行结束时清，按时间回滚最后清）。
- **只回滚没翻好的 / 按时间回滚**（C12）：`rollback($batch, ['only_bad'=>true])`（`Audit_Logic::only_bad()`，批次记 `partial_rollback`，其余备份行以后仍能整批回滚）；`rollback_since($time, $auto_only, $seconds)`。命令行 `wp aitp audit rollback <批次> --only-bad`、`--since=… [--all]`（默认只回滚自动修复批次）。按钮放第 4 批。
- **只翻这批页面**（C04）：批次记录 `visit`（完整页面项）→ `visit_batch()` → `Queue::start_pages()`（从 `start_target()` 拆出）；`Queue::entries_for()` 给没有 `visit` 的旧批次按网址查队列。
- **TP 自己不翻的文字**（E03/E12）：`tp_skips()` 用反射调 `TRP_Machine_Translator::should_translate_string()`；体检不报、修复不改、复查算 ok、测试记录不记（下载的新行带 `tp_raw`）。
- **界面文字复数**（C17）：gettext 行 `plural_form > 0` 用 `original_plural` 比对；`original_single` 保证 0.7.0 之前的备份照常回滚（`same_original()`）。
- **自动修复其它**（C13/C20）：每次启动批数默认 1；没有已知页面时停在 `no_page`（带条数），不再显示「完成」；点启动不在表单请求里推进（`spawn_cron()`）；停止时显示上一批的数字；启动确认框写语言、条数、每批行数、批数、每日字符上限。
- **界面**（只做 5 处安全小改）：总览按「确定是错的 / 需要人看」两列 + 参考折叠；列表默认只看第一档（筛选 `f_tier`，非「待处理」状态默认全部档）；「全部改回」只改第一档、确认框写条数和语言分布；改回成功后「上次操作」提示里出「只翻这批页面」按钮；修复记录写明回滚只恢复本批改回的行（C18），过期记录标「记录已过期（备份行仍在）」，行不在了提示可能被 TP「优化数据库」清掉（E11）；宽表格窄屏横向滚动（`.aitp-scroll`）。
- **顺带修的第 1 批回归**：PCRE2 10.40 起 `\p{Syriac}` 等按「扩展归属」匹配，阿语拉长符和阿拉伯-印度数字被算成叙利亚文 / 它拿字母，好阿语译文被报 `foreign_script`；`Text::script_class()` 支持时改用 `\p{sc=…}`。
- **表结构 8**：`aitp_audit` 加 `tier` 列和 `state_tier` 索引；新表 `aitp_batches`。`upgrade_to_8()` 用 SQL 给旧发现补档、把旧选项里的批次复制进新表（`INSERT IGNORE`，选项保留，回退旧版照常读）。只加不删，TP 的表不动。
- **新文件**：`includes/wp/class-aitp-batches.php`、`tests/unit/test-v070-repair.php`。
- **新选项键**：无（`aitp_autofix_state` 多了 `mapping`、`mapped`、`run_wide`）。
- **代码审查后改的 9 处**（Opus 审查，2026-11-15）：① TP 原样保留的行（旧体检记成「没翻译」）修复时删掉这条发现、`autofix_pick()` 也不挑，自动修复不再空转；② 批次记录不再整表读：`batches($since, $limit, $id)` 按需读，回滚 / 下载 / 「只翻这批页面」只读本批，后台只读最新 30 条（更早的用 `batches_before()` 数），测试记录只读本次测试以来的；③ 命令行按时间回滚默认只回滚自动修复批次，连手动批次要加 `--all`；④「大部分错误行没页面」按实际有页面的行数比，不再拿批大小比；⑤ 自动修复中途停止已清过整站缓存，批次做完时重新挂上「运行结束清一次」；⑥ 复数界面文字的已验收条目兼容 0.7.0 之前按单数记的（`is_accepted()` 也认 `original_single`，`row_accepted()` 对界面文字按体检方式重读）；⑦ 同原文组里被人标「不是问题」的兄弟行不跟着改回（`dismissed()`）；⑧ 复查时「同原文另一行已翻好」要那一行本身过检查（或是人工翻译）才算 ok；⑨ 接手被截断的批次时条数从备份行数，`auto_unjudged()` 只接手有备份行的批次。
- **已知问题（不做）**：C15 整站「导出候选 → 导入」不能续跑（第 4 批收进「高级」）；C16 体检「同一译文」「邻近行」两步不分时间片（53 万行跑通过）；C19 已验收清单唯一键不含清单名。

### 第 4 批 小白版首页（2026-12-19～20，方案见 `private/0.7第4批-小白版方案_第四稿_2026-12-19.md`）

- **新文件**：`core/class-aitp-home-logic.php`、`wp/class-aitp-admin-home.php`、`wp/class-aitp-connection-test.php`、`wp/class-aitp-selfcheck.php`、`wp/class-aitp-switch.php`、`wp/class-aitp-fixall.php`、`tests/unit/test-home.php`、`dev/e2e/demo-old-engine/`（e2e 用的「旧翻译插件」替身）。
- **入口**：设置 → AI 多语言助手，不带 `tab` 或 `tab=home` 进首页；原来 7 个页签的地址照旧打开，页签条上多「← 回到首页」，叫「专业工具」。admin-post 和 AJAX 动作名都是 `aitp_home`（见第 2 节 admin-home 一行）。
- **调用链**：「开始使用」= 浏览器逐项跑上线前检查（AJAX `do=check`，有必须先改的就停）→ `AITP_Admin_Home::start()` → `AITP_Switch::switch_to()`（先存快照，一次写完 TP 设置并核对）→ 顺手开始清点页面。「全部修好」= `AITP_Fixall::start()` → `AITP_Autofix::start()`（批 50、只跑 1 批）→ 判定通过时 `AITP_Fixall::checked()` 改成批 200、不限批数 → 页面开着时 AJAX `fix_step` 推进并重画卡片，关掉页面靠 cron。
- **AJAX 都先切回当前用户的语言**：`AITP_Admin::owner_language()`（TP 在 AJAX 里把 `determine_locale` 固定成站点语言），首页、站点地图、补翻队列、体检、自动修复、页面映射的 AJAX 都调。
- **新选项和设置**：见第 5 节「第 4 批（首页）」。不改表，表结构仍是 8（2026-12-22 夜起版本号是 9、12-23 起是 10，表没变，只为触发重查，见本节最后两条）。
- **新 transient**：`aitp_home_flash_<uid>`、`aitp_scan_total_<scan>`（检查进度条的总数）、`aitp_fix_bytes_<md5>`（修好费用的估算），都在 `aitp_` 前缀下，卸载时一起清。
- **停用 / 启用**：停用本插件时如果 TP 正用它自动翻译，就把 TP 的自动翻译关掉并记 `aitp_mt_paused`；再启用时恢复（多站点逐个站点做）。
- **数字从哪来（不新建表）**：今天翻译了 = 当天 `aitp_log` 里 `call` 事件的 `translated` 之和；本月花费 = `aitp_usage` 本月用量 × 设置里的价格表；没翻完的外语页面 = `AITP_Queue::estimate()`；AI 拿不准 = `aitp_review` 里 open 的条数；修旧译文 = `aitp_audit` 里 open、tier a、页面正文、没被自动修复试过的。
- **性能**：首页在测试站 28 毫秒；JS 12.5 KB。
- **测试站试装后改的 4 处**（Codex 在 Hostinger 测试站上试装 0.7.0，2026-12-20）：① `AITP_Admin::notices()` 不再显示「HHG 仍在用、去换引擎再停用 HHG」的红色提示（OKAY 的阿语方向靠 HHG，照做会出事），改成本插件没在用时只在插件列表和仪表盘显示一条蓝色提示指向首页；② `AITP_Admin_Home::language_names()` 按当前界面语言取名，语言由 `AITP_Admin_Home::page_locale()` 决定：切换过语言时取 `$wp_locale_switcher->get_switched_locale()`，否则取 `determine_locale()`。**不用 `get_locale()`**：TranslatePress 会把它过滤回站点语言，测试站复看时就是这样露出来的。日期一律用 `AITP_Admin_Home::when()`，按界面语言的写法，中文是「2026年12月21日 03:25」；③ 上线前检查的定时任务一项写出下一次时间、没排上时提醒；④「保存并测试」下面说明会试翻一句、费用不到 0.01 美元。语言名靠 PHP 的 intl（ICU 数据要全，Alpine 一类精简镜像只有英文），没有时退回 TranslatePress 的英文名。
- **测试站真密钥一轮后改的（2026-12-21）**：
  1. **模型下拉**：第 1 步每家 AI 服务都有一个「模型」下拉。
     - 可选的型号在 `AITP_Home_Logic::model_choices()` 里，第一个是推荐的，必须和 `AITP_Provider_OpenAI::presets()`、`AITP_Settings::GEMINI_MODEL` 一致，有单元测试管着。
     - 最后一项「其他模型」可以自己填型号：填的名字用 `clean_model()` 检查，选的是哪个由 `picked_model()` 判断。
     - 下拉里会写明价钱约为推荐型号的几倍（`model_tag()`），价格取自价格表。
  2. **推荐型号更新**：ChatGPT 改用 gpt-6.1-terra，智谱改用 glm-5.3-flash，OpenRouter 改用 google/gemini-3.8-flash。
  3. **价格表**：`default_prices()` 按 12-21 各家官网的价格重写。
     - Gemini 3.8 Flash 写的是 2027 年的价钱（1.50 / 7.50），年底前实际只收一半。
     - DeepSeek 写的是高峰价。
     - 站点上的价格表如果还是旧的默认值、没人改过，`AITP_Settings::get()` 会自动换成新的。
  4. **暂停时的计数**：已经写进去、还没记账的那一批也算进「修好了」（`AITP_Fixall::shown()`，只用于显示）。
  5. **停下后能接着修**：试修因为失败太多（`too_many_failures`、`many_left`）停下时，卡片上给「接着修」；因为把英文存成了译文（`english_saved`）而停下的不给。

  6. **看得到模型**：首页底部写「AI 服务：Google Gemini，模型 gemini-3.8-flash」；第 1 步做完后那一行也带上模型名。
  7. **脚本直接写进页面**：admin.js、admin.css 不再用单独的文件地址，由 `AITP_Admin::asset()` 写进后台页面。原因：有的主题（测试站的 ZeroY）会去掉地址里的 `?ver=`，浏览器一直用旧脚本。

  以上由 e2e 首页组第 11b 条、第 16 条管着。
- **收尾一批（2026-12-22，Alan：「直到这个专题的所有问题都开发完成」）**：
  1. **每月花费上限**：首页「本月花费」里设（也在专业工具 → 全部设置）；设置向导的第 2、3 步也有同一个表单（`render_cap_in_setup()`，2026-12-22 测试站 v5 复验后补：站点还在用旧翻译服务时首页只有向导，而换过去之前就该能设上限）。填错时提示写在输入框下面（`set_flash( …, 'cap' )`），手机上不用往上翻。这一页有没有这个表单由 `cap_on_home()` 判断：没有时（例如正在用本插件、密钥却没了，向导退回第 1 步），到上限的横条按钮和仪表盘上的提示（`cap_url()`）改去「全部设置」里的同一个字段。
     独立审查后补上的（2026-12-22 晚）：
     - **填了没保存也算数**：上限框里填了数字、没点旁边的「保存」就点「开始使用」或「现在把全站翻好」，脚本把这个数字一起提交，服务器先保存再开始（`cap_along()` → `save_cap()`）；不是数字就不开始，回到输入框报错。没有脚本时和以前一样，要先点「保存」。
     - 上线前检查进行中，上限表单先锁住，免得保存把检查打断。
     - 填错后框里留着刚才填的内容，摘要那一行仍是原来的上限。每次要发请求前看一次：访客翻译（`AITP_Translator`）、AI 复核（`AITP_Pair_Checker`）、补翻队列（`budget_block()` 的 `month_cap`）、自动修复和「全部修好」。到了就不发新请求，翻好的照常显示，下月 1 号（UTC）或调高上限后接着做。修到一半碰到上限时，没翻的行放回原来的译文，不会留英文。花费按请求当时的价格记进 `aitp_usage`，以后改价格表不影响已经记下的。
     独立审查后补上的（2026-12-22）：
     - 手动重置也先看上限：剩下的钱不够翻选中的行就不重置（`AITP_Audit::repair_blocker( 行数 )`）。上限到了时，手动重置过、还没人访问到的行，由一次性任务 `aitp_month_cut`（`AITP_Audit::month_cut()`）从新到旧逐批放回；人暂停在半路的自动修复也一样（`AITP_Autofix::month_cut()`）。
     - 等不到回答的请求按估算计费（`AITP_Spend_Logic::unanswered()`）：多数服务商照样收钱。
     - 自动修复剩的钱不够一整批时先缩小批次，最少 20 行（`MIN_ROWS`）；开始等下个月之前先把该整站清的缓存清掉；没东西可修时直接算完成，不再显示「等下个月」；手上有没做完的批次时，「继续」不看剩余额度。
     - 到上限后每次打开页面仍会来问一遍：译文缓存和失败记录改成各一次查询（两个存储类的 `prime()`），日志每种语言每小时最多一行。
  2. **日志**：筛选、网站时区、翻页、下载。
  3. **命令行**：`status`、`test`、`doctor`、`switch`、`switch-back`；危险命令要 `--yes`。
  4. **只能整站清的缓存**自动清（见 `class-aitp-cache-purge.php` 那一行）。Cloudflare 官方插件没开「自动缓存管理」和 APO 时收到通知也不清，这时列为「要手动清」。
  5. **后台列表**：语言写「法语 (fr_FR)」；待复核列表带「在编辑器里打开」「看这一页」（`AITP_Audit::page_of_texts()`）；测出来的模型能力写成人话；密钥不能加密、地址在内网时提醒；每个输入框都有名字，页面里没有重复 id；手机宽度下每个页签都不撑出屏幕（日志、待复核在手机上一条一块）。
  6. **没有 curl 并行的服务器**：一次发一个请求，每发一个先看时间（`AITP_WP_Transport`）。

  由 e2e 的 `spend`（4 条）、`spend2`（4 条）、`tools`（7 条）三组、`home` 组第 3b、3c、4、4b 条和 `test-spend.php`、`test-log.php` 管着。
- **测试站完整演练后改的（2026-12-22 夜）**：v7 在测试站真花钱修了 50 段，试修没过 5% 这一关。拿测试站 9,075 段「确定翻错」逐条复算，5,740 段是误判（文章标题），改完规则后只剩约 3,500 段真错。
  1. **检查规则**（`AITP_Audit_Logic::check_row()`、`AITP_Validator`）：
     - `as_stored()`：TP 把文章标题的原文存成转义标签（`&lt;trp-post-container …&gt;`）、译文存成真标签，比较前先换成同一种写法（只对这层包装，别的转义标签不动）；只有译文带这层包装时，去掉再比。标签真的丢了、换了，照样查得出。`unchanged()` 用同一办法判断「译文就是原文」。
     - `AITP_Rules::is_code_only()`：整段只有产品型号（`OK-NEW08`）而译文把型号改了（西语 `OK-NUEVO08`）→ 新代码 `code_changed`，算第一档，能自动修。判得很窄：开头最多 4 个字母，后面有连着 3 位数字或「-NEW08」这样的一截，并排除 `NOT_A_CODE` 里的普通词、单位、月份、货币、标准代号（`STEP-1`、`300PCS`、`3-IN-1`、`DEC2026`、`UV400` 都不算；以后发现漏的往里加，加进去只是改回照常送 AI）。其余仍归「需要人看」。
     - `AITP_Validator::adapted()`：译文用的是同样的词、但按目标语言的写法写了 → 不再算「没翻译」，按「原样留下的名字」处理：新译文再问一次模型才存，检查时 3 个词以上给人看。只认三种写法：德语多了大写（`SKU-Management`，新连字符后面是小写的不认；没有新连字符、只多大写的 `Related Products` 另给标记 `capitals_only`，存但留给人看）、西语多了 `¿ ¡`、法语标点前多了空格；5 个词以内、不含普通英语词。只差引号、省略号、破折号的仍算没翻译。
     - `source_residue`：原文引用的别国文字（英文里的「增值税发票」）留在译文里不算残留，条件是译文里每一串都能在原文里原样找到、字数不多于原文（`AITP_Text::runs_within()`），而且译文不能只剩引用的那几个字；源语言自己的文字、或原文大半都是这种文字时照旧算。这条也管新译文放行，放宽要小心：整段中文答案曾因此能存进法语（独立审查查出，已堵）。
     - `AITP_Markup::is_markup_only()`：只有标签的原文（`</body>`）译文为空不算错。
  2. **不送 AI 的文字又多三种**（`AITP_Translator::translate()` 直接原样回答）：断掉的标签 `<span id="footnote`（`AITP_Text::is_tag_fragment()`；以前被拒两次、第 3 次让模型思考，多花 2,000 多 token）、只有标签的、只有产品型号的（开着「保护型号」时）。
  3. **旧结果自动重查**：表结构版本 9（不改表）。`upgrade_to_9()` → `AITP_Audit::recheck()`：以前检查完过的站点，更新后在后台自己重查一遍（只读、不花钱，53 万段约 6 分钟）；查到一半的从头来；修复在跑或暂停、TP 没启用、或别的请求正查到一半（检查锁被占）时，先记在选项 `aitp_recheck`，下一次后台步进、打开首页和每天再试（`recheck_due()`）。自动重查保留花过钱的结论：`auto_retried` 和 AI 检查的 `ai_mismatch`（人点的重查不保留）；停下来的修复卡片留着（还能撤销），撤销过的收掉。
     自动修复挑行时还会用当前规则再核一遍（`still_wrong()` → `AITP_Audit_Logic::again()`），已经不算错的不修、不花钱。
  4. **访客打开页面时正文优先**（`AITP_TP_Engine::translate_array()`）：TP 整页只有 10 秒，网址、标题、结构化数据是一段一段先送的。访客打开页面时，正文轮到之前的零碎调用合计用满 3 秒（`FEW_SECONDS`）后就不再接新的。「轮到正文」看 TP 发翻译前的过滤器 `trp_translateable_strings`：页面本身有 `<body>`，结构化数据里的一段没有（`AITP_Plugin::page_text_turn()`）；不按段数猜，正文只有几段的短页面也不会被挡。超过 10 段的调用（`FEW`）任何时候都不挡，作保险。慢模型答过一次、还需要再问却没时间的（要确认的名字、被拒的回答），也记一次失败退避（原因 `deferred`），免得访客每次打开都重新付费；分段的长文除外。这种记录只挡访客，不挡后台访问（`AITP_WP_Failures::binding()`），修复也不算「AI 拒绝」（`AITP_Audit::refused()`）。后台访问、后台页面、编辑器、命令行不受影响。
  5. **修好的费用估计**：`estimate_cost()` 第三个参数是零散的行数，每次请求固定带约 560 token 说明，修复平均约 3 段一次请求。
  6. **「没修好的清单」多一列 `reason`**（为什么不合格，后台语言的人话）。
  7. **修复的第 2 轮起只走还没翻完的页面**（`AITP_Audit::urls_left()` → 批次的 `again` → `AITP_Autofix::round_urls()`）；`batch3` 组第 3b 条管着。改批次访问进度时，`ui` 是在 `round_urls()` 里的位置，不是在 `urls` 里的。
  8. **给「不知道在哪个页面」的错译自己找页面**（v8 实测，2026-12-23）：阿语 1,054 段确定翻错里 672 段（64%）因此修不到，绝大多数是产品标题，TP 不把标题和文章关联。已知页面上的都修完以后，`Pagemap::likely_plan()` 按三种线索猜页面：文字里自带的文章编号（`Autofix_Logic::post_id_in()`）、是哪篇文章的标题（`Pagemap::posts_named()`，写法变体见 `spellings()`）、哪篇文章正文里有它（把正文读一遍、所有文字一起找，每次最多 8 秒，下次从停下的文章接着找，每段最多 3 篇）。**只是猜，所以先只读访问**（每次最多 200 页，7 天内读过、或本次运行里读失败的跳过），页面真显示了这一行才修。测试站读 349 页后 672 段剩 1 段，没花钱。找完的语言记在状态 `searched`（**开找之前就先记上**，服务器中途掐断也不会一直重试同一种），找到一半记在 `search`（语言、文章编号、第几次）。
     - 「第一次碰巧在别的页面看到」（WooCommerce「相关产品」每次随机换）的行，第 1 轮没翻到时，`urls_left()` 把它自己那篇文章的页面补进第 2 轮（每行每轮一页，带 `own` 标记），并记进批次的 `urls`（撤销时也清它的缓存）。`own` 页面只是猜的：打不开不算网站的错，记进批次的 `skip`，不再试。
     - 找页面时连着 5 页打不开、或一页都没读成，就拿一个已知好的页面试（`visit_check()`）：也打不开就停在 `visit_check`，不能说成「找不到显示它们的页面」；正在试时请求被掐断，下一次接手（`i` 已到末尾）也按这个停。被服务器中途掐断的语言记在 `cut`，最后停在 `search_cut`。因网站原因停下的（打不开、签名不通过、找页面被掐断），首页卡片直接给「接着修」，再开始时失败计数清零；网站打不开自己页面的那几种另给「看怎么解决」（去补翻队列页，那里能测内部访问）。答了 200 但插件没报到的（`note` 不为空）不算读过。购物车、结账、我的账户页不猜（`Queue::skipped_ids()`）。
     - 剩下真找不到页面的：自动修复仍停在 `no_page`，但首页卡片算「修好了」（`Fixall::stage()`），另写一行「还有 N 条没动」。以上由独立审查（2026-12-23，两轮，先后 10 处和 7 处）查出后改定，`pagemap` 组第 4b、4c 条（共 4 个用例：全站打不开、找到标题自己的页面、碰巧在别处看到、自己的页面打不开）管着；测试页名字以 `lost-` 开头的不进主题导航（测试用 mu 插件），否则标题会出现在每一页上。
  9. **访客等着时，一个请求只装模型来得及翻的字数**（`AITP_Translator::START_SECONDS`、`TOKENS_PER_SECOND`）：按测试站 73 次请求量出来（2.2 秒 + 每秒 99 个输出 token）。以前 10 秒里一个请求装约 830 token，要 15 秒，必被截断：钱花了，访客没看到。改后首次打开从 13 段变 31 段，没有请求被截断。请求数的统计不再把没发出去的减两次（日志里出现过 -6）。

- **用 53 万条真实译文重放后改的（2026-12-23，表结构版本 10，不改表）**：把测试站六种语言的全部机器译文（53 万条）只读导出到本机，改一条规则就全量重放一遍、对比前后（工具在 `private/工具脚本/本机重放/`，约 10 秒一遍），再随机抽样看对不对。重放前「确定翻错」4,021 条、「需要人看」25,750 条；重放后 44,801 条和 4,249 条。
  1. **按规则修（不用 AI、不花钱）**——两类旧引擎留下的毛病，确定、可逆，所以不交给模型：
     - `lead_lost`：译文开头的编号或数字被删了（原文「4. Official…」译文没有「4.」；「0.4 mm」成了「4 mm」；「1,000+」成了「000+」）。根因是 HHG 把译文开头的「数字 + 点」当成批内编号删掉。约 16,768 条。
     - `extra_period`：译文自己的句号后面又多一个英文句点（日语「…です。.」）。根因是旧版 TranslatePress 的「补回标点」；本插件早已关掉它（`trp_disable_restore_punctuation_patterns`），新译文不会再有。约 25,000 条（几乎全是日语）。
     - 纯规则在 `AITP_Audit_Logic::quick_fix()`（`restore_lead()`、`drop_extra_period()`）：补回或去掉以后**整条重新过一遍检查**，缺的数字变少、没有冒出任何新问题才算数，否则不动。`QUICK_CODES`、`quick_sql()`、`quick_only_sql()`（除了这两类没有别的毛病）。
     - 写库在 `AITP_Audit::quick_fix()`：拿写入锁 → 先插备份行（`aitp_repair`，`exact = 1`）→ `UPDATE … WHERE status = 1 AND BINARY translated = 旧值`（被人改过就不动）→ 再检查一遍：干净了发现标 `fixed`，还有别的毛病就更新码、继续留给 AI。批次记录带 `quick = 1`、`wide = true`（这些行可能在任何页面上，清一次全站缓存）、`auto_result = 'ok'`（`AITP_Batches::auto_unjudged()` 不会把它当成没评判的 AI 批次接手）。一批最多 2,000 行（`QUICK_BATCH`）。
     - 撤销和别的批次一样：`rollback()` / `rollback_since()` 逐字节还原；带 `quick` 的批次还原后把那几行按现行规则重判一遍，发现重新打开。
     - 接进「全部修好」：`AITP_Autofix::step()` 在每次运行的第一批之前先跑规则修（状态里的 `quick`：`batch`、`fixed`、`done`），不占批数、不受花费上限限制；修好一些就发 `aitp_quick_fixed`，`AITP_Fixall::quick_fixed()` 记进 `fixed` 和 `quick`。费用估计不算这些行；到了每月上限但还有能免费修的，`Fixall::start()` 不拒绝。首页卡片写「其中 N 段按固定规则就能修好」，做完写「其中 N 段是按固定规则修好的」；前面有 CDN 时提示清全站缓存。
     - 命令行 `wp aitp audit quick-fix [--lang=] [--yes]`（不带 `--yes` 只数数）。专业工具的修复记录里标「按规则修的，没用 AI」。
     - **拿不准就不动**（独立审查后加的，2026-12-23）：译文自己换了编号写法的不补（`numbered_in_words()`：「一、」「第三步」「a)」「II.」「Premièrement,」「أولاً:」；原文编号后面自己就有这类词的除外。只数数的词（Erstens、Premièrement、Po pierwsze、Thứ nhất…）直接算；也能当普通词用的（first、erste、prima、segunda、première）要后面跟「, : . ) -」单独当标签用才算，「Erste Schritte」「Prima della spedizione」「Segunda a sexta」是普通正文、照补；「步骤 + 数」也算（「Schritt eins:」「步骤一：」「Bước một:」）；译文开头是一两个词加冒号、而原文编号后面不是这样开头的，也当作用文字写了编号（「Punkt elf:」，词表收不全；只看带空格书写的文字，只认冒号——逗号不算，「Technische Ressource, die …」是普通句子，真实数据里有一千多条被删了编号的译文是这样开头的）；带「步」字的标签也算（「Zweiter Schritt:」「الخطوة الأولى:」）；表示先后的词也算（Ensuite、danach、luego、затем、ثم、Đầu tiên…，数到十：Sechstens、Sixièmement），英语的 next / then / finally 一并收进表里，原文自己就这么写时照补；别的文字的单字母编号也算（「أ.」「а.」「가.」）；阿语先去掉会挪位置的音符再比）；源语言把「第几」和日期写成「数字 + 点」的（德语、丹麦语、瑞典语、芬兰语、捷克语、波兰语等：「1. Platz」「19. Jahrhundert」「10. Oktober」），不管译成什么语言都不补（列表编号和序数分不出来）；小数只在译文开头正好是小数点后面那串数字、后面不再跟数字时补，并且数字后面的东西两边**确定**是一回事（`same_unit()` / `unit_of()`，只认白名单）：表里的同一个单位（「mm、мм、ミリ、毫米、مم」，米、厘米、英寸、英尺、磅、百分比、美元这些的全称，月、年、周、天、小时、分钟、倍、镜片折射率 index、million、billion 也在表里；「g/cm³」连斜杠后面一起比）；一模一样的词（「USD」「inch」）；同样的符号加同一个数字（「0.5–0.8 mm」对「5〜0.8 mm」）；连接词加同一个数字（「1.67 or 1.74」对「67 ou 1.74」）；数字后面只有一个括号备注、两边括号里都不是度量单位（「1.50 (standard plastic)」对「50 (plástico padrão)」）。别的一律不补，留给人看：两边是表里没有的两个词（「1.5 meters」→「5 pieds」、「17.8 pounds」→「8 Kilogramm」、「9.15 am」→「15 minutos」）、符号后面跟着词（「0.5-centimeter」→「5-Millimeter-Linse」）、译文数字后面是月份名或「1er mai」这种写法（「12.25 Christmas 2025」→「25 décembre 2025」是日期）。换了单位的正确译文因此不会被改：「0.5 cm」→「5 mm」、「1.25x」→「25 %」、「0.30 dollars」→「30 Cent」、「0.5 x 0.3 cm」→「5 x 3 mm」；编号后面紧跟标签或括号的（`1.</strong>`、`4.)`）不补；译文开头不是普通数字（`٤`、`４`）的小数不补；千分位只在用点做千分位的目标语言里补（日语里「1.000」读作 1）；句尾的「!.」「?.」如果那个带标点的词原文里就有（「Yahoo!」）不去句点。这些情况都留给 AI 或人。原文的编号在最前面、后面才是标签的（`1. <strong>Choose</strong>`），补回去也放在译文最前面，不塞进第一个标签里。补完和原文一模一样的（「4. Logo」各语言都这么写）不算变坏，照补。
     - 修好就清缓存：规则修的全部做完那一刻清一次全站缓存，不等后面的 AI 部分（它可能要等到明天的额度）；规则修正在跑时被暂停，也补清一次（`AITP_Autofix::step()` → `end_run()`）。
     - 运行中途有人在专业工具里把规则修的批次回滚了（这次运行的任何一批，状态里 `quick.ids` 记着全部批号），整次运行停下（`rolled_back`），不会再改一遍、也不会拿去让 AI 花钱修；这个检查排在「等一会儿再继续」的判断前面，`AITP_Audit::quick_fix()` 自己在写入锁里也再查一次（返回 `rolled_back`）。
     - 计数口径：AI 以前试过没修好的行（`auto_retried`），规则能修的仍算进「确定翻错」的总数（`Fixall::wrong_by_lang()`），和 `quick_count()` 一致。到了每月上限，规则能修的部分仍可以「继续修」。估价的行数和字数用同一个条件算（`Fixall::cost()`，只算要交给 AI 的行）。
     - 没做的：规则修不登记站点地图的更新时间（改动小，行在哪些页面上也不一定知道）；请求被中途杀掉时，那一小段已改的行不计入首页「已修好」的数字（数据在，能撤销）。
     - **决策记录**：以前的规矩是「修复只走『改回未翻译 → 重翻』，不加直接写新译文的路径」。这两类破例，理由：改法是确定的（不靠模型、不靠语义判断）、改完整条重新检查、先备份、可逐字节撤销；让 AI 重翻 4 万多条要花钱，还可能翻出别的毛病。放弃的做法：整批交 AI 重翻。**这条路不许扩到要判断语义的情况**。
  2. **升成「确定翻错」的**（抽样全是真错）：`too_long`（译文长出几倍，是别的段落的译文，1,451 条）；句子里的产品型号被改或丢了（`code_changed`，原来只管整段只有型号的；`product_code_missing()`；只是中间多了空格的不算，`code_kept()`：「RAL7035」写成「RAL 7035」、「CES2025」写成「CES 2025」留给人看；按字母和数字的交界分段，段内必须连着、前后不能再接字母数字，「RAL 70351」、「AB-12-345」写成「AB-123-45」都算改了；相邻两段都是数字的中间必须有分隔符，「AB-12-345」写成「AB-12345」算改了；单个字母按大小写比，「A1001」不会被「da 100 a 1001 pezzi」冒充；看不见的方向符、软连字符、全角写法不算改；各段都在、挨得很近、只是换了顺序或隔了个短词的（「2025年CES」「RAL Nr. 7035」）也留给人看——只限两段的型号，中间不能有别的数字，「OK 11093, 11092」仍算被改）；`format_leak` 多三种——结构化数据片段当成译文（`"@type": "FAQPage",`）、TP 的百分号占位符 `1TP3T` 留在译文里、「8%」变成「81%」（`percent_leak()`；原文自己就有「1% 到 11%」这种区间的不算）；日语译文整段是中文（`AITP_Validator::NOT_JAPANESE`：简体字、中文虚词；`OLD_FORMS`：日语不用的繁体字，其中日本人名校名还在用的旧字体 `NAME_FORMS`（慶應、國學院、獨協）不单独定性，只有这些字的整段汉字译文留给人看（`no_kana`）；原文里没有才算 → `wrong_script`；只有汉字、看不出是中文的仍是软提示 `no_kana`）。
  3. **不再误判的**：「原样没翻」数单词前先去掉型号（`AITP_Rules::strip_codes()`，「OK-NEW18 - image 1」这类不算）；标准号后面跟的「-rated」「-accredited」不算标准号的一部分（默认模式尾部改了）；「100MB」写成「100 MB」不算丢；数字单位两边都认（「10 Million Club」原样留在日语译文里不算丢数字）；「多加的说法」词表放宽（make sure、medical-grade、on hand、storage、number-one 这类平常话不再触发；法、西、葡的「最好」要带冠词才算；日语去掉「一番」）。
  4. **A15**：源语言是中日韩时，「1亿」和「100 million」算同一个数（`AITP_Text::expand_number_words()`）；中日韩的数字写法能算出来的都算（`AITP_Text::cjk_numbers()`：「3千万」「1万2千」「三万」「五百」「1億1900万」；「千克、千米、千瓦」的「千」不是数，「千万不要」「十分」没有数字不算；范围只写一次单位的两个数都带上，「5-10万」「3~5千」「5-10 million」；「300多万」按 300 万算；单位之间隔一个空格的照算，「3만 5천」「1億 2千万」；译文那一边单独的「十大」「上千种」「百万副」「百分之百」「二〇一〇年」也算数，单个汉字数字不算——「第三者」「一般」是词，而且算了会让日语、中文里被删掉的列表编号查不出来），算出来和另一边对得上就不算丢。还对不上的，只有一种情况降成软提示 `number_format`、不拒收：原文是「数字 + 单位」而译文用单词写（「1.2亿」→「well over a hundred million」），并且每个丢的数都是这样的、译文里的数词够数、那个数的裸数字没出现在译文里（「300万」译成「300 users」是少了一万倍，硬错误）。别的一律是硬错误 `number_mismatch`：韩语里的「만」「천」是常用音节，不能见到就放过；英语译成中文时「数百」这种含糊说法不能顶替丢掉的年份。`expand_number_words()` 现在带语言：「mil」只在西语、葡语里是「千」（英语「3 mil film」是厚度），土耳其语的「bin」同理；越南语、荷兰语、土耳其语、波兰语、印尼语、阿语的「千、百万、十亿」也认；译文是中日韩文字时先展开单位再找数量词，「300 pieces」译成「300万件」里的 300 不算「还在」；千分位符号按语言认（「1.500 mil」「1,500 million」）。
  5. **更新后自动重查**：`AITP_Schema::VERSION`（当时 10，0.7.1 起 11），`recheck_new_rules()`（原名 `upgrade_to_10()`）→ `AITP_Audit::recheck()`（原来挂在 9 上）。`tier_sql()` 按码算档，旧发现的档位重查时一起更新。
- **0.7.1：正式站第一次只读检查后改的（2026-12-23，规则版本 11，不改表）**：okayeyewear.com 查 116.3 万行，「确定翻错」4,145 条，逐类抽样后查出两处误判，改完重判剩 3,351 条，其余一条没变。
  1. `AITP_Audit_Logic::as_stored()`：原文和译文都带**一模一样**的转义外壳（`&lt;trp-post-container …&gt;`）时，两边都去掉外壳再比。以前外壳里的 trp / post / container / data 被当成日语、阿语译文里残留的英文（`english_residue`，779 条，全是误判；这些译文是 Codex 校对时写入的，保留了转义写法，测试站没有，所以之前没测到）。外壳不一样（别的文章编号、少了收尾）照旧报错。
  2. 校验器第 6 步：译文里单个的希腊字母是符号（ΔE、βチタン），不算 `foreign_script`；连着两个以上才算。检查和实时翻译入库都用这一条。
  - **测试台的两个坑（同一天查清，不是插件的问题）**：① `signature` 组用完只删了两个测试页，没清页面记录（`aitp_pagemap`、`aitp_pagestr`），后面照这台建的副本里日语、阿语的几段只认得这些已删的页面，`audit`、`autofix`、`home` 会在 `english:ja` 上失败；旧规则配残留数据同样失败，新规则配干净数据全过。现在它自己清掉。② `quickfix` 组要求「剩下的问过 AI」，但好译文还在 `aitp_cache` 里，修的时候一次都不用问，以前能过是碰巧；现在先清缓存。
- **总表核对后补的（2026-12-23）**：
  1. **A24**：HTTP 200 里夹着报错、错误码是单词的（中转站常见），按文字认出是密钥错（401，含「令牌已过期」；`invalid token` 后面要是句尾或标点才算，`invalid token count`、`invalid token at position 5`、JSON 里的 `invalid token '<'` 不算；`authentication service overloaded`、`upstream authentication failed, please try again later` 是对方服务器的事，不算密钥错）、没钱（402，含「额度不足」「额度已用尽」「预扣费额度失败」；同样的话如果说的是每日、每分钟的额度，那是限额不是欠费，按限流或每日限额等着；但提到充值的仍算没钱；HTTP 403 带「额度不足」也算没钱，不提示去查密钥；403 说的是限流、配额的按限流等，不停用；429 里说预付余额用完、到了每月花费上限的算没钱，不再一直重试）、限流（429）、模型不存在（404）还是内容问题（400），不再一律当成服务器错误反复重试（`AITP_Provider::status_from_text()`）。
  2. **A16**：长文分段翻到一半，因为限流、熔断、超时、网络、密钥或余额问题停下的，已翻好的段留着下次接着用（`AITP_Translator::KEEP_SEGMENTS`）；因为文字本身翻不过去的才清掉。
  3. **A20**：并行发出的请求也服从站点设置——`WP_HTTP_BLOCK_EXTERNAL` 拦着的不发，挂在 `pre_http_request` 上的（防火墙、测试）照样先问，顺序和参数同 WordPress 自己（先问过滤器、再看是否拦截；`AITP_WP_Transport::multi()`、`wp_args()`）。
  4. **访客等着时的后几波请求**：请求大小是按这一轮开始时剩的时间定的，前几波用掉时间后，剩下的时间等不到回答的那些不发了，留给下次（`AITP_Translator` 里 `$meta[…]['need']`）。
  5. **全部设置**：换 AI 服务时去掉上一个服务的接口地址（`AITP_Settings::sanitize()` 和 `admin.js` 两处都做），免得新密钥发到旧地址；改了没保存时连接测试按钮变灰并提示；「去 TranslatePress 选引擎」的提示带链接、写的是下拉框里的原名。
  6. **专业工具**：站点地图页和体检页里只显示语言代码的几处改成「名字（代码）」（`AITP_Admin::lang_label()`）；修复记录加「只回滚没修好的」（同命令行 `--only-bad`；自动修复正在处理的那一批不给点）和「再多显示 100 批」（C12）；首页 `many_left` 的停止原因不再说成「网站打不开自己的页面」。
  7. **决定不做**（原因）：B14 多站点网络（卸载、停用只管当前站；没有这种站点要用）；D33 设置导出导入（删除插件前自己抄一下密钥、保护词、术语表；停用不删）；D34 `Requires Plugins` 头（TranslatePress 装在非标准文件夹名下的站会被 WordPress 拦着装不上）；A03 一次回答里四分之一以上译文相同仍按错位重翻（宁可多翻一次）。

  独立审查（2026-12-23，Opus）：数据安全主线没查出问题；查出的 1 条严重（换了编号写法的译文会被再加一个编号）、9 条一般、10 条轻微，除上面写明没做的两项外都已改，各有单元测试或 e2e。
  第二轮复审（2026-12-23，Opus）：查出 1 条严重（丢了数字时，只要文字里有「万、千、만、천」等任一字就降成软提示，韩语和中文里很多真丢数字的会被放过）和 17 条一般、轻微的，改了 16 条，写在上面各条里；没改的两条只影响「要人看」一档的提示词表和个别繁体中文译文降为软提示，写进了已知限制。
  第三轮复审（2026-12-23，Opus，只看第二轮新写的代码）：查出 1 条严重（「0.5 cm」译成「5 毫米」这类换了单位的正确译文，会被补成「0.5 毫米」）和 8 条一般、轻微的，都改了；改完用 53 万条真实译文重放，和改前相比只有 2 条结果不同，都是变对了。重放还拦下两处改过头的：单位认不出就不补会漏掉 50 条真被截掉的小数（改成整数部分不是 0 就补）；日语「只有一个旧字体就只提示」会漏掉 7 条真的繁体中文（退回原来的判法）。
  第四轮复审（2026-12-23，Opus，只看第三轮新写的代码）：查出 3 条要紧的——「整数部分不是 0 就补」有漏洞（倍数译成百分比、月.日译成日期、米译成英尺）；连接词「x」「a」被当成单位；中日韩数字的范围、约数、带空格写法会让正确译文被拒收——和 11 条一般、轻微的。要紧的 3 条和大部分一般的都改了，各有单元测试；改完重放，和第三轮改前相比仍只有那 2 条不同。第五次是只看「按规则补小数、补编号、型号」三块的窄复查（279 条构造的输入）：查出第四轮放宽的三条路径仍会把正确译文改坏（日期带年份、「1er mai」、全称单位换算、连字符后的单位、单位后恰好跟着同一个数字），于是改成上面的白名单；改完用报告里的 50 条反例重跑，都不再补；用测试站真实译文重放，和改之前一条不差（真实数据里要补的都还在补）。
  没改、写进已知限制的：单个汉字数字（「五种颜色」「第三代」）不当数字；「10K」「3M」这种后缀不认；「1亿」译成「one billion」只给软提示（数量词前面是 one / a 时算不出数值）。

  由 `test-v070-stored.php`、`test-v070-queue.php`、`test-providers.php` 里的新项和 e2e 的 `quickfix` 组（6 条）、`openai` 组新增的 1 条管着。

  由 `test-v070-stored.php`（11 项）和 e2e 的 `oldresults` 组（8 条，含一个仿 SEO Pack 逐段翻结构化数据的真实短页面）管着。两轮独立审查（2026-12-22 夜）先后查出 6 处和 8 处，都已改，写在上面各条里。
  测试台的规矩：各组可以任意顺序、分到几台上并行跑，所以**每组开头自己清掉别的组可能留下的设置**（`aitp_queue_settings` 只剩一种语言时，`audit` 组种不下日语、阿语错译）；查页面正文只看 `<body>` 里面（开着 Yoast 时 `og:description` 会引用正文原文）；改了表版本号，`batch3` 和 `oldresults` 里写死的版本要跟着改。

- **0.8.0：网址和标签比得更准（2026-12-23，规则版本 12，不改表）**：独立审查时发现、和自己的 AI 无关也成立的两处误判。①网址后面紧跟中文、日文、韩文、泰文时，这些字不算网址的一部分（`AITP_Text::URL_REGEX`；默认语言是中文、日文的站，正确译文会被判成「网址变了」）。网址自己带这些字的（`https://ja.wikipedia.org/wiki/眼鏡`）分不清到哪里为止，所以比较两边的网址用 `AITP_Text::addresses_not_in()`：只有这种「字和字之间不空格」的语言（`AITP_Languages::runs_on()`），才允许网址在网站名之后、任何一个这种字的前面结束；用空格的语言（英文、法文、德文……）网址必须整个一样，`…/équipe` 变 `…/été`、`…/wiki/眼鏡` 变 `…/wiki/鏡` 都会退回。两个网址紧挨着写（`…/眼鏡とhttps://…`、`www.a.com|www.b.com`、中间是 `•` `—` `★` 也一样）会拆开各算各的，第二个丢了、换了都认得出。网站名后面直接跟半角 `,` `;` `!` 和文字（「官网:https://example.com,欢迎」）时，网址到网站名为止。不分语言，网址都可以在一个「不是字母也不是数字」的符号前面结束（`AITP_Text::NO_ADDRESS`：阿拉伯语逗号 `،`、印地语句号 `।`、破折号、`～`、`★`、表情、零宽空格，还有 `|`）；比较时要用统一标点**之前**的写法，因为统一以后「—」变成「-」，就分不清是不是网址的一部分了。`https://眼镜.中国` 这种网站名不会被截短。已知认不出的：中文、日文里网址后面整段路径被丢掉（`https://x/产品/abc` 变成 `https://x`）；同一个网址里，长破折号或 `|` 后面那一截丢了或变了（`…/Michelson–Morley` 变 `…/Michelson–Gale`）；匈牙利语、芬兰语、泰米尔语把词尾直接贴在网址后面时会退回一次，提示里请它空一格；②TranslatePress 存译文时会改写 `style` 的空格和分号、把裸的 `&` 写成 `&amp;`，比较标签前先统一写法。单元测试在 `test-validator.php`、`test-agent.php`；OKAY 六种语言 11.6 万条译文重放，改前改后结果差异 0 条。
- **0.8.0：数据库没响应，不等于「没有」（2026-12-23，不改表）**：WordPress 读库失败时给的是空结果，和「真的没有」长得一样。以前体检读一张表失败，会当成「这张表读完了」，把后面的问题记录当成「已经好了」删掉；撤销碰上 TranslatePress 停用、语言被删或读失败，会把备份记成「那一行不见了」，以后再也退不回去。现在：
  - **约定**：`AITP_Audit`、`AITP_Batches` 里凡是会据此改数据、或者记成「做完了」的读取，都带最后一个参数 `$sure`，没读到就抛 `AITP_Db_Error`（读之后 `check()`，写之后 `saved()`）；只拿来显示的保持原样。`AITP_Agent` 用静态标志 `self::$sure`（锁里面一律为真）加 `stored()` / `store()` / `surely()`。**别用 `get_option()` 读这类状态**：它读失败会把「没有这个选项」记进对象缓存。新写的代码照这个来。
  - `Audit::out_of_reach()`：动手前先问能不能动（`no_tp` = TranslatePress 停用，`database` = 数据库不响应）。体检、按规则修、回滚见到就停，什么都不改，界面和命令行说清是哪一种。
  - **体检** `step()`：哪一次读写没成，就停在上次存好的位置，下一步从那里接着，最后结果和没出过错时一条不差。同一个地方连着 10 分钟（至少 5 次）都不行才跳过（`stuck()`；上次就是因为同一个错误跳过的，这次只等 1 分钟，记在 `like`；跳过的记在状态的 `left`，体检页有一行「数据库一直没响应，这次没查」）：那张表以前查出来的问题原样留着。只有「不相关的原文用了同一段译文」那一步不行时，只跳过那一步。
  - **回滚**：一份备份只有确实知道那一行怎么样了才划掉。读不到、存不进的算 `failed`，留着下次再来；同一行有两份备份时，新的没退成，旧的不先退。原文对不上的，先分清是「那段文字被删了」还是「这不是当时改的那张表」（网站换过主语言）：批次记录里有 `from`（当时的主语言，0.8.0 起记），和现在一样就是被删了，划掉（`missing`）；不一样，一份都不划掉（`not_here`）。没有 `from` 的老批次照旧看是不是连一半的原文都对不上。一段原文都对不上（表被清空、正要重新导入）也按「不是当时那张表」留着，等表回来。这样留下的段数记在批次的 `away`，不挡「测试记录」撤销（`undo_blocker()`）。语言从 TranslatePress 设置里删掉以后表还在，照表名找得到，照样退（`table_of_backups()`）。
  - **几段有问题，不拖住其余的**：回滚时前面几段连着存不进，就从整张清单各处抽 8 段先试（`Audit_Logic::spread()`）：有存得进的，说明只是那几段有问题，其余照退；一段都存不进，说明整张表坏了，马上停，不把几万段挨个试一遍。一段就等了 5 秒以上（那一行被别的程序锁着）也马上去试别处，第二段还这么慢才停。撤销自己的 AI 那几批时，一批在等另一批，而另一批暂时放弃了（`undo.later`），这一批也跟着进 `later` 等，不丢。译文放回去了、发现清单却写不进时，译文算数，下一轮再把备份划掉。先后看备份行的编号（`newer_batches()` 返回 备份编号 => 批次），同一段被甲、乙、甲三次改过也能退回最初。
  - **WordPress 自己会拒绝一些查询**：表的字符集装不下某个字（老的 `utf8` 表碰上表情符号）时，它不把查询发出去，也报错，而且每次都一样。这不是数据库没响应。`by_text()`（按原文找行，`same_original_rows()`、`originals_elsewhere()` 都走它）报错时先用一个普通的字问一次：答得出，就对半拆开，找出那一条问不了的原文，当作「这张表里没有」；答不出，才算数据库没响应。
  - **写了，但不知道写没写进**（写的时候断线）：`write_row()` 再读一次，读得到就照读到的算，读不到返回 `null`：备份一定留着，不当成「没改」；批次记录也留着（三处修复都是），「撤销这次修复」才找得到它。
  - **每月上限到了以后收回没翻的段**（`month_cut()`、`Autofix::cut_batch()`）：一张读不了的表试 5 次就轮到下一批，不让一种语言挡住别的语言；别的都收完了，跳过的那几批每小时再来一次（进度里的 `again`），直到收完或者到下个月。
  - **偶发的一次失败**自己再试一次：写译文和还原（`write()`）、存备份（`backup()`，三处修复共用）、放锁（`AITP_Lock::release()`，不然别人要等它过期）。
  - 测试在 `agentedge` 场景组：`hiccup`、`hiccup_own` 让每一次查询轮流失败一次，`left_out` 让一张表一直读不出来，`undo_db`、`_leave` / `_undo` 是撤销时数据库存不进、停用 TranslatePress、删掉语言，`old_utf8`、`few_rows`、`many_rows`、`gone`、`in_turns`、`undo_turns`、`undo_waits`、`no_answer`、`month` 是上面后加的几条。
- **0.8.0：补翻队列等回报**（`AITP_Queue::visit()`，2026-12-23）：页面有时先把内容发完、过一会儿才写回报。装了对象缓存（LiteSpeed、Redis）的站，同一次请求里第一次没读到，缓存插件会记住「没有」，再等也没用：那一页明明翻好了却记成没回报。现在每次都强制问后端（`wp_cache_get( …, true )`）；没有对象缓存的站清掉 `notoptions` 再读。0.7.1 就有的老问题。测试开关 `aitp_e2e_late`，在 `signature` 场景组。
- **0.8.0：TranslatePress 的每日字数在装了对象缓存的站上清不掉**（`AITP_TP_Quota::write_counter()`，2026-12-24）：TP 计数时直接写数据库，每天第一次翻译时用 `update_option( …, 0 )` 清零；对象缓存里还是前一天的 0，WordPress 以为没变就不写。结果字数只加不减，几天后到上限，自动翻译整个停住，和用哪个引擎无关（TP 3.3.9、3.4.5 都这样）。本插件挂 `pre_update_option_trp_machine_translation_counter`，新旧值一样时自己写进数据库。读今天的字数也一律问数据库（`used_today()` → `AITP_Queue::tp_counter()`），不用 `get_option()`。在 `quota` 场景组。

## 8. 站点地图同步（2026-12-19 并入，方案见 `docs/站点地图并入方案.md`）

把独立插件「Alan Multilingual Sitemap Sync」1.1.0 搬进来，再加上修复后自动登记。类名一律 `AITP_Sitemap_*`，不用原来的命名空间 `Alan\MLSync`，两个插件同时装也不会重名。

- **新增文件**：`core/class-aitp-sitemap-logic.php`、`core/class-aitp-sitemap-feed-logic.php`、`wp/class-aitp-sitemap.php`、`-store.php`、`-bridge.php`、`-feed.php`、`-scan.php`、`wp/class-aitp-admin-sitemap.php`、`wp/aitp-sitemap-compat.php`；测试 `tests/unit/test-sitemap.php`；本机场景 `sitemap`（`dev/e2e/scenarios.mjs`）和 SEO Pack 的测试替身 `dev/e2e/mu-plugins/aitp-e2e-seopack.php`。
- **改到的原有文件**（都只是接线）：主文件（加载清单、插件说明）、`class-aitp-plugin.php`（`boot()` 两行）、`class-aitp-admin.php`（页签、脚本配置）、`class-aitp-admin-audit.php`（修复记录多一列「站点地图」、`id="aitp-repairs"`）、`class-aitp-audit.php`（只读方法 `batch_changes()`、回滚结尾的动作）、`class-aitp-autofix.php`（判定后的动作）、`class-aitp-schema.php`（卸载）、`class-aitp-cli.php`、`admin.js`（`reload`、读子地图自动继续）、`admin.css`。
- **谁管事**（`AITP_Sitemap_Logic::decide()`，每个请求只有一种状态）：关闭 → 独立插件开着（它管，本插件不挂钩子、不写库、不定义老函数，页签只读）→ 缺依赖 → `amss_schema`=2（本插件管）/ =1（等「备份并升级」）/ 其它（更新的版本，不动）→ 没表（`ensure()` 建表，建不成记原因、不自动重试）。
- **不会同时生效**：桥接只在 `owner()` 为真时干活；独立插件在 plugins_loaded@30 注册，本插件在 @31 才判断。老函数 `amss_record_verified_changes()` 只在独立插件的文件不在站上时才由本插件定义（否则以后再启用独立插件会因函数重名启用失败）。
- **数据**：不改 `amss_*` 的表名、列和含义，随时可以换回独立插件。`AITP_Schema::VERSION` 没动。
- **自动登记只算什么**：页面正文（词典）里的行、复查结果是 `ok`、TP 自己记在这篇文章正文里的页面（`post_parent_id`，不算页面映射见到的；同一段文字在 20 篇以上文章的正文里出现算共用文字，不登记）、正文指纹前后不同。证据写 `aitp-batch-<批次号>`，时间是复查通过的那一刻（重试沿用第一次的时间）。
- **真实 SEO Pack**：2026-12-19 Codex 在装了真 SEO Pack 的 OKAY 隔离副本上验过（120 份地图逐字节对照通过）。它查出的三处已改：没开 SEO Pack 也启用（补了检查）；独立插件文件还在时 `wp amss` 用不了（和老函数脱钩）；大子图超时（`scan()` 快读）。改完后同一天它复验过（`Codex回复_3`）：三处都通过；网址清单要重写的那一次请求约 209～236 毫秒，Alan 定这一次另算、上限 250 毫秒（见 `docs/站点地图并入方案.md` 末尾）；**修复后自动登记还没在真 SEO Pack 上验过**，留到测试站完整演练时一起看。

## 9. 用自己的 AI 来翻（0.8.0，2026-12-23；产品方案 v1 的 8 项 Alan 全部按建议定）

用户有 ChatGPT / Claude 会员、额度用不完时，让自己电脑上的 Codex 或 Claude Code 来修译文、补译文。插件只开一个接口等它来，不碰会员账号、不发一个请求给 AI 公司、不花 API 的钱；网站用着别的翻译引擎（例如 HHG）也能用。不改表。

- **新增文件**：`core/class-aitp-agent-logic.php`、`wp/class-aitp-agent.php`、`-agent-api.php`、`-admin-agent.php`；测试 `tests/unit/test-agent.php`；本机场景 `agent`（走完整流程，造数据 `dev/e2e/agent-seed.php`）和 `agentedge`（38 种意外：中途死掉、数据库写不进、每次查询轮流失败、一次领很多包……，全在 `dev/e2e/agent-edge.php` 里造）。
- **改到的原有文件**：主文件、`-plugin.php`、`-settings.php`、`-schema.php`（卸载清单）、`uninstall.php`、`-tasks.php`（`update()`、`first()` 解 JSON）、`-autofix.php`（AI 在干活时「全部修好」不启动）、`-admin.php`、`-admin-home.php`（放卡片、转动作）、`-admin-audit.php`（修复记录里标「自己的 AI」）、`-cli.php`、`-sitemap-feed.php`、`-audit.php`（下面「撤销的先后」）、`admin.js`、`admin.css`。
- **接口**：JSON-RPC 2.0（MCP，协议版本 `Agent_Logic::PROTOCOLS`），无状态，GET / DELETE 回 405，不收批量。工具四个：`status`、`next`、`submit`（返回里直接带下一包）、`release`。一把钥匙都没有或开关关着时整个地址 404。钥匙不对时握手和列工具照样通，调用时才用人话说「请到首页重新连接」，不给任何网站内容。
- **钥匙**：`aitp_` + 43 个随机字符，网站只存 SHA-256；最多 5 把；90 天没用、或者连接的人不再是管理员，就失效。放在请求头 `X-AITP-Key`（有的主机会吞掉 `Authorization`，有的登录插件见到不认识的 Bearer 会拒绝整个 REST 请求），也认 `Authorization: Bearer`。
- **阶段**（`aitp_agent` 的 `phase`）：`trial`（试翻，每包 10 段、语言轮换、不做按规则修）→ 满 50 段 `look`（等人看）→ 点「继续」`rest`（以后不再试翻，`trusted`）→ `limit`（到这次的上限）/ `paused` / `stopped`（连着 3 包不过关；或者 `halt = not_saved`：数据库写不进）/ `done` → `undoing` → `undone`。做完 24 小时内又有新活，接着算同一轮；超过就开新的一轮（撤销只管这一轮）。
- **先后**：上次退回来的和没人交的 → 确定翻错的（规则修不了的）→ 没译文的。规则能修的由插件自己修（每次领活顺手修一步，每步最多 300 段）。
- **不发的**：人工译文、已验收的、TranslatePress 自己不翻的、纯编号 / 尺码 / 日期格式 / 结构化数据 / 纯标签、一条块级译文拆出来的旧行（`block_type = 2`）。
- **不发的：不再使用的旧中文标题**（0.8.1）：装 Yoast 时后台是中文，标题模板就是中文的，每个分类页、搜索页、作者页的每一页都拼出一个「…归档 - 第 N 页」「您正搜索 …」「…，作者…」「…没找到页面」，TranslatePress 一个个记下来（OKAY 六种语言 10,052 条，占没翻的近三成）。模板改成英文以后它们哪一页都不显示了，翻了白花额度。`Agent_Logic::is_old_title()` 按这四种固定写法认，只在 `take_new()` 和 `count_step()` 里用（「确定翻错」的照旧修）。
  - 模板还在用的（`wpseo_titles` 里还有这个词）照样发，页面上看得到；源语言是中文的站不管。
  - **没有用「原文里有中文就跳过」**：日语页面上现在用的标题里有「2ページ目」，文章段里有「7月 4, 2026」，公司名后面可能括着中文，一刀切会漏翻正在用的内容。OKAY 上这样的有 315 条，都照样发。
  - 补翻队列和访客翻译不用改：它们只翻打开的页面上真有的文字。
  - 没翻的段数每天才数一次；数法变了要马上重数，所以计数里记着数法版本（`TODO_V`），以后再改「哪些算」时加一。
- **不发的：网站已经有译文的同一句话**（0.8.2）：WordPress 把同一句话写进页面时有好几种写法——标题里是 `Kids' frames`，meta 标签里是 `Kids&#039; frames`，订阅源里是 `Kids&#8217; frames`，wptexturize 以后是 `Kids’ frames`——TranslatePress 每种存一行、各有各的译文。OKAY 正式站 2026-12-24 补的 25,308 段里有 7,290 段（29%）是这种，白花了 AI 的额度。
  - **怎么算同一句**：`Agent_Logic::spell_key()`——解开实体、把弯引号 / 长短横线 / 省略号 / 不换行空格折成普通写法以后逐字相同（大小写也要同）。带标签的、解开以后出现 `<` `>` 的（页面上当文字显示的代码）、`&amp;amp;` 这种、超过 1000 字节的，一律不算（返回空），照旧发给 AI。
  - **怎么找**：数据库没法按「解开以后相同」查，所以 `Agent_Logic::spellings()` 把一句话可能的写法都列出来（每类符号各自换写法，最多 48 种，没有这些符号的句子一种都不列、不查库），`AITP_Agent::twins()` 用 `original IN (…)` 走 TranslatePress 自带的索引查，查回来的再用 `spell_key()` 逐条核对（数据库的比较比它松）。
  - **用哪一份**：人工译文（status 2）优先，再取最新的一行；这份译文要按「它是这一行的译文」过一遍 `check_row()`，有任何发现、或者体检里那一行还挂着没处理的问题，就不用，这一行照旧发给 AI。
  - **怎么写**：在 `take_new()` 里当场写，走 `write()`（先备份、进这一轮的批次、能随「全部撤销」退回），记在 `added` 里，另记 `copied`（卡片上多一行「新补上的里面有 N 条……直接用了，没用 AI」）；不算进 AI 的条数（`leg`、当天数、上限）。
  - **几种写法都没译文**：同一包里只发最新的一行，其余的等它存好以后照用（`$sent`）；它的另一种写法正在别的工具手里（`known()` 是 `JOB`）时也等。等的时候把 `hit` 置 1，保证还会再扫一遍。
  - **试翻阶段不抄**（`$copy = $rules`）：试翻只改给主人看的那 50 段；`any()` 只是看有没有活，也不抄（它拿的是状态的副本，写了没处记）。
  - 没翻的段数：能抄的那些仍然算「没翻」，抄完由 `off()` 减掉。
  - **查库走 `AITP_Audit::by_text()`**：解开实体以后可能出现表存不下的字符（老 `utf8` 表 + 写成实体的表情），WordPress 每次都拒绝执行这种查询；直接查会让整个功能永远回「网站忙」。`by_text()` 把这种写法当成「没有」，其余照查。
  - **抄的时候没写进去的**：表暂时不接（`write()` 的 `again`）就回「等一下再来」，连着 4 次还不行、或者是表存不下的字符（`failed`），记进留给人的名单（`not_saved`），不再试、也不改发给 AI。
  - **抄过去的译文多过两道**：命名实体解成字符（`plain_entities()`，只留 XML 也认的五个——这一行可能是订阅源里的写法）；多出网址的不抄（和 AI 交稿同一道 `addresses_not_in()`）。
  - 等着的那一行所等的另一种写法，如果在同一次请求里被放掉了（别人已经翻好），不宣布做完，回「再来一次」（`$held`）。
- **给程序看的时间**（0.8.2）：订阅源的 pubDate（`Tue, 29 Dec 2026 07:00:00 +0000`）和 ISO 8601 时间由 `AITP_Text::is_machine_date()` 认，`Translator::fixed_translation()` 让它原样返回，所以哪个引擎、哪个 AI 都不翻它，也不计入没翻的。已经被翻成「mar, 29 dic 2026 …」的，体检报 `date_changed`（确定翻错、规则能修，`QUICK_CODES`），按规则修把原文放回去。起因：2026-12-24 用 Codex 补没翻的时候把 955 个这样的时间发了出去，782 个被翻了，旧文章的订阅源时间格式因此不标准。TranslatePress 默认不让爬虫触发自动翻译，所以这些时间以前一直没人翻。
  - 字母时区（GMT、EST）只在「有星期 + 有秒」的完整写法里认；`15 Jan 2027 10:00 GMT` 可能是给人看的活动时间，照常翻。
  - 体检规则变了，所以数据库版本升到 13（不改表）：升级后已经做完的体检会在后台自己重做一遍，`date_changed` 才会出现；数法版本 `TODO_V` 升到 3。
- **怎么判**：硬毛病退回、写明原因，第 3 次还不过就留给人（`agent_no`，在改动清单末尾）；软毛病退回问一次，再交一样的就收下、进「待复核」；整包当作对错位、一条不写的情况（`judge()`）：第一次交的段里三成以上（至少 3 段）不过关、而且不只是「没翻」这类毛病；或者 10 段以上的包过半不过关；或者三成以上（至少 5 段）不同的原文交来同一句译文。连着 3 包这样就停下，零碎小包里没有可用译文的段累计 10 段也算一包（`tally()`）。同一包重复交认得出来，不会写两遍。
- **写库**：写锁 → 备份行 → `UPDATE … WHERE 内容没变` → 行变了算「别人已经处理」。每批最多 2,000 段、最多开 6 小时。
- **撤销的先后**：规则批和 AI 批同时开着、交替写，所以同一段可能先在编号大的批次里改、后在编号小的批次里改。`Audit::newer_batches()` 原来按批次编号判断先后，53 万段真实译文上试撤销，40 段停在中间那一版；现在按备份行的编号判断（谁的备份晚谁后改），还在等别的批次的，`comes_again()` 让这一批最后再来一次。已发布的「全部修好」是规则全修完才轮到 AI，结果不变。
- **原来没有译文的行**：备份里存 `NULL`，还原也是 `NULL`（以前会还原成空字符串，TranslatePress 见到「空字符串 + 有译文状态」会当成故意留空、不再翻）。
- **给 AI 的话**：说明用英文写，AI 自己用用户的语言转告；里面提到后台页面名和按钮名的地方是占位，发出去前换成连接人后台里看到的真实名字（`AITP_Agent::named()`）。
- **速度**（本机，53.3 万段真实译文）：领一包 0.01 秒，交一包 0.5～0.7 秒，撤销 30,365 段 29 秒、六种语言逐段比对 0 差异。瓶颈在 AI 出字的速度。
- **请求中途死掉**（主机超时、致命错误）：译文是一段一段写的，每段先有备份，批次号在写第一段之前就记进状态。下次任何调用、暂停、撤销、重连之前先跑 `settle()`：当前批次里的备份比记过的数多出来的，逐条看网站上是不是真改了——改了就补数，没改就删掉那条备份。所以撤销不会漏。按规则修的批次号也是写之前就记（`quick_fix()` 的 `begin`）。
- **数据库写不进**（满了、坏了）：备份存不进时，用同样大小的一串 x 再试一次（`refused()`）：能存，说明只是这一段有怪字符，留给人；不能存，整个停下（`halt`），手里那包原样留着，首页和 AI 都说清原因。以后每次调用先试一次，能存了就自己接着干，不用回后台点「继续」。领活时登记不进任务表也一样停：没登记的包交不回来，AI 会白翻。备份存得进、译文存不进（表坏了一张）也算：这时每包只给 3 段（`weak`、`TRY_ITEMS`），反复给同几段，直到有一段存进去，不让 AI 白翻；只有个别段存不进时，那几段退回去再来，3 次还不行就留给人（`not_saved`）。
- **没人交的活**：一段领出去没交、30 分钟后放回；隔 5 分钟以上又领走又没交，算一次，4 次就留给人（`once_more()`、`LOST`、`no_answer`），不然最后几段会让每次对话都从它们开始、永远做不完。马上重复要同一包（回答在路上丢了）不算。
- **撤销途中数据库存不进或 TranslatePress 停用**：自己再试，卡片说清是哪一种。存不进的那一批排到队尾，别的批次先退。满 10 分钟一段都没放回去、每一批也都轮过了，才先放过一批（`STUCK`），以后每批再给 1 分钟；放过的记在 `undo.later`，数据库只要又存得进一段，它们就重新排队。最后还是没退成的，结果里写明「有 N 段没能放回去」，备份还在，修复记录里能再退。
- **重新连接、断开时数据库有一句没答**：要读的都在换钥匙之前读完。所以结果只有两种：新钥匙给出来了、能用；或者什么都没变、旧钥匙照旧（`agentedge` 的 `key_db` 让每一句查询轮流失败）。
- **别的插件的钩子**：`update_option` 存成功以后，别的插件（活动日志一类）在钩子里自己的查询失败，会留下 `last_error`。`store()` 只看 `update_option()` 有没有存成，不看这个。
- **一次领很多包**：在外面的段数算进试翻的 50 段和上限（`in_hand()`）。没有名额了，再来领就把它手里最早那包再给一次（附一句「先交这包」）；手里没有的工具告诉它「都在别的工具那里」。一把钥匙最多同时拿 20 包。
- **同一段原文好几行**（两个访客同时打开新页面时 TranslatePress 会存重）：页面上用的是先查到的、有译文的那一行。所以已经有译文的不发（不然会盖住人写的），都没译文的只发最新一行（`spare()`，自连接走 `original(100)` 索引，53 万段的表 300 个编号 1 毫秒）。
- **标签**：判断一段能不能发，看 TranslatePress 清洗（kses）以后标签变没变：变了的（`onclick`、`whatsapp:`、表单）怎么翻都存不回原样，不发。比较时先把样式写法和 `&` 统一（`Markup::signatures()`），否则 `style="color: #333; …"` 这种会一直被退回。
- **小站**：AI 要干的不到 50 段时不停下来等人看，直接把规则能修的也修完（`hand()` 的 `$finish`），否则剩几段会永远卡在「试翻」。撤销仍然能整个退回去。
- **卡片上的数字**数的是「多少段」，不是「改了多少次」：规则先改、AI 又改的算 AI 的一段；撤销后按每一段最后怎样分成放回 / 有人改过留着 / 已经不在 / 没能放回（`outcome()`）。还剩多少从最新一行往下数，AI 也从最新一行往下干，所以边数边干时，已经干掉的只减「数过的那部分」（`off()`、`TODO` 的 `at` / `down`）。别处回滚了一批以后，减多少看备份表里还剩多少没退（`recount()`），不看「这次退了几段」：回滚可能退到一半就被主机掐断。点「继续」时也核实一次。
- **人撤销了修复**：不管撤的是哪一批，正在干活的 AI 都先暂停——规则修好的、AI 翻好的，撤完它马上会再改回来。人点「继续」才接着干。自动修复自己退回没修好的那几段时不暂停（那时 AI 本来就在等它）。
- **决策记录**：接 MCP 而不是让用户填会员账号——后者违反 AI 公司的使用条款，也不该由插件保管；四个工具合成「领一包 / 交一包」而不是把词典整个开放——AI 只能碰插件发出去的段，写什么都要过同一套检查；没有做 OAuth——Codex 和 Claude Code 都支持自定义请求头，少一套登录页。
