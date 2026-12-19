# AI Translator for TranslatePress（中文名：AI 多语言助手）

站在 TranslatePress 上用的一个插件，两样功能：**AI 翻译**和**站点地图同步**。后台在「设置 → AI 多语言助手」。

TranslatePress 的 AI 翻译引擎，支持 **Google Gemini 原生接口**和**任意 OpenAI 兼容接口**（OpenAI、DeepSeek、智谱、OpenRouter、中转站）。

核心原则：**宁可不翻，不能翻错。** 每条译文按编号对应，整批先判断是否错位，再逐条校验（数字、链接、HTML、品牌词、型号、尺码、是否真的翻译了、是否被截短……），不过关的不保存、之后自动重试。

**补翻队列**：在后台一页一页访问各页面的译文版本，让没人访问过的页面也提前翻好；有速度上限、每日字符上限、给访客预留 TranslatePress 额度，接口出问题时自动等待。

**旧坏译文体检与修复**：用同一套校验器扫描 TranslatePress 里已有的机器译文（错位、英文、截短、结构化数据损坏、占位符丢失），可导入外部候选清单、可选 AI 复核；人工勾选后先备份再改回「未翻译」交给补翻队列重翻，按批次逐字节回滚；人工译文从不动。人工核过的译文可以导入「已验收清单」，永不被修复；TranslatePress 用的不是本引擎时，补翻队列和修复都会停下。

**站点地图同步**（需要 Yoast SEO + TranslatePress SEO Pack，没装就什么都不做）：译文修好并复查通过后，把这个语言网址在站点地图里的 `<lastmod>` 更新成验收时间，搜索引擎才知道这一页的译文变了。修复后自动登记，也可以手工登记、导入表格、按批次撤销。默认是「观察模式」，只记录、不改站点地图，要人确认才切到「同步」。原来单独装的「Alan Multilingual Sitemap Sync」插件的数据原样接着用，两个同时开着时只有它生效。网址（slug）翻译仍然是 TranslatePress 的事，本插件不碰。

- 使用说明（英文）：见 [readme.txt](readme.txt)
- 站点地图同步的方案和取舍：见 [docs/站点地图并入方案.md](docs/站点地图并入方案.md)
- 架构与维护：见 [docs/架构与维护.md](docs/架构与维护.md)
- 测试报告：见 [第一期](docs/测试报告-第一期.md)、[第二期](docs/测试报告-第二期.md)、[第三期](docs/测试报告-第三期.md)

## 下载

在 [Releases](https://github.com/alankongx/ai-translator-for-translatepress/releases) 下载附件 `ai-translator-for-translatepress.zip`。之后的新版本会在 WordPress 后台自动提示更新。

**不要用仓库页面的「Code → Download ZIP」安装**：那个包的文件夹名会变成 `ai-translator-for-translatepress-main`，还带着测试和开发文件，不是安装包。还没有 Release 时，用 `dev/build-zip.sh` 自己打包（生成在 `dist/`）。

## 使用顺序

适用于新站，也适用于**之前用过 HHG for TranslatePress 或其他 AI 引擎**、留下了没翻译的页面或错译的网站。

### 一、安装和切换引擎

1. **先做整站备份**（主机面板或备份插件），至少要包含数据库。
2. 「插件 → 安装插件 → 上传插件」，上传 zip 并启用。需要 TranslatePress（免费版即可）已启用。
3. 「设置 → AI 多语言助手 → 设置」：选接口类型，填 API 密钥和模型，保存后点「运行连接测试」，确认能连通。品牌名、型号写进「保护词」。
4. 「TranslatePress → 设置 → 自动翻译」：打开自动翻译，引擎选「AI 翻译（Gemini / OpenAI 兼容）」，保存。
5. 原来用 HHG 的：到插件列表里**停用** HHG，**先不要删除**，万一要退回可以马上重新启用。以后稳定运行一段时间再删。
   - 引擎没换过来之前，本插件的补翻队列不会跑、修复也会拒绝，后台会显示红色提示——不会出现「装了新插件、实际还在用 HHG 翻译」。
   - HHG 和本插件不要长期同时启用。

### 二、补齐没翻译的页面

6. 「设置 → AI 多语言助手 → 补翻队列」：点「生成页面列表并开始」。队列在后台一页一页访问各语言页面，TranslatePress 照常把没翻的文字交给引擎翻译。
   - 先用默认速度（每分钟 4 页）和每日字符上限，观察一两天再调。
   - 站点关了 WP-Cron 时，可以把这个页面开着点「从本页立即推进」，或用 `wp aitp queue run`。
   - 用了 CDN 或服务器整页缓存的，要让带 `aitp_nc` 参数的请求不走缓存。

### 三、查出并修复旧的错译

7. 「设置 → AI 多语言助手 → 体检与修复」：点「开始体检」。体检只读，不改任何数据，也不花 AI 费用。
8. 有人工核过、确认没问题的译文清单，先用「加入已验收清单」导入（按编号 + 原文 + 译文；编号对不上时按原文找）。这些行永远不会被修复。
9. 有外部整理的错译候选清单，可以用「导入候选清单」导入，只有和网站当前内容完全一致的才会加入。
10. **先给要修的页面做映射**：「设置 → AI 多语言助手 → 页面映射与测试记录」，填页面地址（默认语言，每行一个）、选语言，点「映射这些页面」。它以「只看不翻」的方式打开每个页面一次（不花 AI 费用、不改数据），记下页面上显示的是哪些文字行。
    - 为什么要做：TranslatePress 只把**文章正文里**的文字和页面关联起来；标题、菜单、主题和页面构建器里的文字不属于任何页面，不映射的话，修复时不知道该去哪个页面重翻。
    - 表格里每个页面 × 语言会显示：TranslatePress 关联的行数、页面上实际找到的行数（机器 / 人工 / 未翻译）、没有对应行的文字数；找到 0 行的标「未覆盖」。
    - 勾选页面可以「下载候选清单」（只含机器翻译的行），再用「导入候选清单」导入，就能按页对比、按页修复。
11. **先小批试**：筛选一种语言、「错误」这一档，勾几十条，点「改回未翻译（先备份）」。只有在已知页面上的行会被改回，每行挑一个显示它的页面进补翻队列重翻；不在任何已知页面上的行保持原样并单独报数（要连它们一起改，需勾选「连不在已知页面上的行也改回」，那样会把该语言的全部页面重新排队）。
12. 等重翻完，打开前台看这些页面，确认没问题，再按批扩大（「筛选结果全部改回」每次最多 1000 条）。
    - 「疑似错位」「待看意思」两档不一定是错的，要人看过再修；可以对它们用「AI 复查」（设置里打开，计入每日字符上限）。
    - 修复后会自动清 LiteSpeed、W3 Total Cache、WP Super Cache、WP Rocket 里的相关页面；**CDN 要自己清**。
13. 哪一批有问题，到「修复记录」里点「回滚」，这一批原样恢复；其间被人手工改过的行保留不动。每批也可以「下载备份」。
14. 手工小批试过、确认没问题后，错误多的网站可以打开**「分批自动修复」**（同一页上，默认关闭）：选语言、每批条数（默认 200，最多 500）和每天字符上限（默认是 TranslatePress 每日上限的一半）、每次启动的批数（0 = 不限；先试时填 1），点「开始自动修复」。
    - 它一次只做一种语言的一批：先备份、改回未翻译，只访问显示这些文字的页面直到重新翻好，再用体检规则检查新译文；这一批合格才做下一批。不需要开补翻队列。
    - 自己会停下的情况：一批重翻后仍有超过 5% 是错的或没翻、有英文被存成译文、AI 接口出错、页面打不开、TranslatePress 不再用本引擎、某一批被回滚、跑完了「每次启动的批数」、批前自检时内部访问打不开或签名不通过，或者有人点了「停止」。到了每日上限就等到第二天继续。
    - 只修「错误」这一档的页面文字；「疑似错位」「待看意思」、已验收清单、人工翻译、结构化数据和界面文字一律不碰。一批做完仍然错的行标成「自动修复后仍然错误」，留给人看，不会反复重试。
    - 每一批都在「修复记录」里标着「自动修复」，可以单独回滚。
    - 只挑在已知页面上的行（同上，先做页面映射）；其余的计入「留给人工处理」。

### 四、在测试站上试（测试记录）

15. 测试前先做整站备份。到「页面映射与测试记录」打开**测试记录**，再开始测试。打开期间本引擎交给 TranslatePress 的每条译文都会连同这一行之前的准确状态记下来。
16. 测完：先在 TranslatePress 里**关掉自动翻译**，到「修复记录」把这次测试的批次都**回滚**（从最新的开始），再点**「撤销测试期间的译文」**（不满足这两条时它会拒绝并说明原因；被回滚过的行不会再动）——仍然完全是我们译文的行恢复到测试前的状态（多半是「未翻译」），之后被人改过的保留。
17. 测试期间 TranslatePress 新增的行（页面上第一次出现的文字）只列出、可下载，**不删除**；要不要用整库备份恢复，由站长决定。

### 五、站点地图同步（可选）

需要 Yoast SEO 和 TranslatePress SEO Pack 都已启用。没装的话，这个页签只显示一句说明，别的什么都不做。

18. 「设置 → AI 多语言助手 → 站点地图同步」。第一次打开是**观察模式**：只记下站点地图里有哪些译文网址，不改站点地图的任何内容。
19. **第 1 步 读一遍站点地图**：点「读一遍全部子地图」，等它读完。之后站点地图每次被访问也会自动更新这份清单。
20. **第 2 步 登记改过的译文**：
    - 在「体检与修复」里修好的页面，复查通过后会**自动登记**（「修复记录」表里多了「站点地图」一列，写着登记了几页）。只登记这篇文章正文里改过的页面；菜单、页脚这类全站共用的文字不登记。
    - 别处改的译文可以手工登记一条，或导入 CSV（列：`url,language,effective_at,before_sha256,after_sha256,evidence,verified`）。导入先预览、再确认。
21. **第 3 步 开始同步**：勾选确认后点「开始同步」。从这时起，登记过的网址在站点地图里显示验收时间；没登记的网址一个字都不变。随时可以切回观察模式，站点地图立刻恢复原样。
22. 登记错了：在「最近的登记批次」里按批次撤销；修复批次整批回滚时，它登记的记录会一起撤销。
23. 命令行：`wp aitp sitemap status | read | import <文件> [--apply] | undo <批次> [--yes] | mode observe|sync | feed <修复批次>`。老命令 `wp amss import / status / undo` 和 PHP 函数 `amss_record_verified_changes()` 照旧能用。
24. 原来单独装了「Alan Multilingual Sitemap Sync」的站点：升级本插件后什么都不会变（两个都开着时由它管）。确认无误后把它停用，本插件原样接手它的记录和模式，站点地图的输出一个字不差；它的数据表不动，随时可以换回去。

### 不会做的事

- 不动 TranslatePress 里标为「人工翻译」的译文；不清空翻译表，不删任何行。
- 不会自己动手修：体检查出来的问题，要么人工勾选修复，要么由人打开「分批自动修复」并点开始；它出问题会自己停，不会一口气改完。
- 不翻译网址（slug）：那是 TranslatePress 的功能。站点地图同步只改 `<lastmod>` 这一个日期，不增删网址、不改 hreflang。
- 不能保证语义完全准确：规则和 AI 复查只拦已知类型的错误，重要页面仍建议人工抽查。

## English

A translation engine for TranslatePress using Google Gemini or any OpenAI-compatible API. Translations are mapped by ID, whole answers are checked for misalignment, and every string is validated before TranslatePress saves it; strings that fail stay untranslated and are retried later. Old machine translations can be checked, repaired page by page (with a page map of which strings each page shows) with a backup, and rolled back exactly; a test journal undoes what was translated during a staging test. With Yoast SEO and TranslatePress SEO Pack, the sitemap dates of translated addresses follow the fixes that were checked (observe mode by default). See [readme.txt](readme.txt).

## 开发

```bash
php tests/run.php                 # 单元测试
cd dev/e2e && docker compose up -d && node scenarios.mjs   # 本机真实链路（详见 docs）
dev/build-zip.sh                  # 打包到 dist/
```

License: GPL-2.0-or-later
