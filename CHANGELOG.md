# Changelog

## [1.40.1](https://github.com/yukazakiri/koakademy/compare/v1.40.0...v1.40.1) (2027-01-01)


**Upgrade note:** Existing installations that have not yet applied `2026_12_28_000001_harden_lms_class_posts_and_submissions` must follow the [LMS publication maintenance window](https://github.com/yukazakiri/koakademy/blob/207e02dce8c861c643d10a33def56228b61ccc3f/docs/src/content/docs/self-hosting/deployment.mdx#lms-publication-maintenance-window), including a verified restorable backup and draining all old writers. This also applies when skipping v1.39.0. Do not perform a start-first rolling update or an image-only rollback: older replicas may expose previously hidden drafts, and the migration cannot restore overwritten legacy statuses.

### Bug Fixes

* **deps:** patch php-diff advisories with version history compatibility ([28f7d99](https://github.com/yukazakiri/koakademy/commit/28f7d99cd7c177a2755c503233bac42bdd01efcc))

## [1.40.0](https://github.com/yukazakiri/koakademy/compare/v1.39.0...v1.40.0) (2027-01-01)


**Upgrade note:** Existing installations that have not yet applied `2026_12_28_000001_harden_lms_class_posts_and_submissions` must follow the [LMS publication maintenance window](https://github.com/yukazakiri/koakademy/blob/207e02dce8c861c643d10a33def56228b61ccc3f/docs/src/content/docs/self-hosting/deployment.mdx#lms-publication-maintenance-window), including a verified restorable backup and draining all old writers. This also applies when skipping v1.39.0. Do not perform a start-first rolling update or an image-only rollback: older replicas may expose previously hidden drafts, and the migration cannot restore overwritten legacy statuses.

### Features

* **api:** mobile productivity platform, faculty portal, FCM channel & hardening ([#868](https://github.com/yukazakiri/koakademy/issues/868)) ([a7175e6](https://github.com/yukazakiri/koakademy/commit/a7175e645588cadddfb24299cc7c04784832d2f1))


### Bug Fixes

* **deps:** patch OpenSpout and CBOR security advisories ([5b30df7](https://github.com/yukazakiri/koakademy/commit/5b30df717ec2aca8bcc0475ee5aebf28bbd6580c))


### Build System

* **deps:** bump the composer-minor group across 1 directory with 5 updates ([#866](https://github.com/yukazakiri/koakademy/issues/866)) ([9b86edf](https://github.com/yukazakiri/koakademy/commit/9b86edfc9163f441deb501b52b9d0c7454af9020))
* **deps:** bump the composer-patch group across 1 directory with 8 updates ([#855](https://github.com/yukazakiri/koakademy/issues/855)) ([82e9191](https://github.com/yukazakiri/koakademy/commit/82e9191caf079635dbe9e3252333cff8d6030e15))
* **deps:** bump the koakademy-modules group across 1 directory with 6 updates ([#854](https://github.com/yukazakiri/koakademy/issues/854)) ([121c9aa](https://github.com/yukazakiri/koakademy/commit/121c9aac5ef2c441d3af5d6530968f8506e2beed))


### Documentation

* link the KoAkademy ecosystem from the README ([207e02d](https://github.com/yukazakiri/koakademy/commit/207e02dce8c861c643d10a33def56228b61ccc3f))

## [1.39.0](https://github.com/yukazakiri/koakademy/compare/v1.38.1...v1.39.0) (2026-12-28)


**Upgrade note:** Existing installations applying the LMS publication migration for the first time must use the coordinated maintenance window in the deployment documentation. Do not perform a start-first rolling update against the incompatible schema.

### Features

* **api:** add student and faculty classroom LMS endpoints, lms.classroom capability, and Pest regression tests ([f7d3dca](https://github.com/yukazakiri/koakademy/commit/f7d3dcab57de561689fd3ae293fb2615403fe3c5))
* **lms:** dynamic grading sheets, classroom UX modernization, and Phase 2 LMS ([#864](https://github.com/yukazakiri/koakademy/issues/864)) ([60b8698](https://github.com/yukazakiri/koakademy/commit/60b8698ef6a9822a21ef2bde716c52ac39a2ba27))
* **mobile:** enable mobile & white-label passkeys with Admin AssetLinks UI ([#865](https://github.com/yukazakiri/koakademy/issues/865)) ([af7f240](https://github.com/yukazakiri/koakademy/commit/af7f240c878ad05e842b3039b3bea8b30897b1a6))


### Bug Fixes

* **security:** patch Composer advisories and document the LMS migration maintenance window ([#863](https://github.com/yukazakiri/koakademy/issues/863)) ([45bd75f](https://github.com/yukazakiri/koakademy/commit/45bd75f45d76583ca9dc3aebb1e9a79790134eb9))
* **deployment:** fail closed on unsafe backups and authenticate Redis health checks ([#851](https://github.com/yukazakiri/koakademy/issues/851)) ([c1cad40](https://github.com/yukazakiri/koakademy/commit/c1cad40194a99feb0fe7e0d63b7709c8c9de8203))
* **docs:** unify public and built-in documentation navigation ([#853](https://github.com/yukazakiri/koakademy/issues/853)) ([1998f97](https://github.com/yukazakiri/koakademy/commit/1998f979d038dc5912d9cfcd926954e8d4148d73))
* **finance:** enforce configured payment reference requirements ([#857](https://github.com/yukazakiri/koakademy/issues/857)) ([6c9aa27](https://github.com/yukazakiri/koakademy/commit/6c9aa2743c708286664d2a99c77c4278abb7819d))
* **lms:** unify class post lifecycle, grading validation, and attachment authorization across web, API, AI, and MCP ([f6de7c4](https://github.com/yukazakiri/koakademy/commit/f6de7c4824c98935b26dbdb4193b841f752edaa1))
* **mcp:** reject hidden handlers before dispatch ([#852](https://github.com/yukazakiri/koakademy/issues/852)) ([0c1e02f](https://github.com/yukazakiri/koakademy/commit/0c1e02f8261eeb861976161eb0bfd3ce72c85fa7))


### Documentation

* **academics:** align prerequisite, grading and waitlist workflows with code ([#858](https://github.com/yukazakiri/koakademy/issues/858)) ([845e4f2](https://github.com/yukazakiri/koakademy/commit/845e4f28d3d43d8396750076e02d12899ecfda55))
* **adr:** propose explicit school context and settings isolation ([#859](https://github.com/yukazakiri/koakademy/issues/859)) ([f8b5ca2](https://github.com/yukazakiri/koakademy/commit/f8b5ca2b468f96e895ba9bfc9d7e4f952c907ddc))


### Code Refactoring

* **lms:** establish shared Learning services, publication states, and school-scoped policy ([103438b](https://github.com/yukazakiri/koakademy/commit/103438b70f94d4a5284fd7cd47bff0aeca9e306e))


### Tests

* **docs:** validate canonical documentation page links ([#860](https://github.com/yukazakiri/koakademy/issues/860)) ([0d6b5b6](https://github.com/yukazakiri/koakademy/commit/0d6b5b682e3f896f3417769e1dfebf95dda1ce09))

## [1.38.1](https://github.com/yukazakiri/koakademy/compare/v1.38.0...v1.38.1) (2026-12-26)


### Bug Fixes

* **ci:** recover stable releases and patch Carbon ([#849](https://github.com/yukazakiri/koakademy/issues/849)) ([58bef84](https://github.com/yukazakiri/koakademy/commit/58bef84556e1e348439a1145b54357e61ffb34cf))

## [1.38.0](https://github.com/yukazakiri/koakademy/compare/v1.37.0...v1.38.0) (2026-12-26)


### Features

* **enrollment:** make household income brackets configurable per institution ([#842](https://github.com/yukazakiri/koakademy/issues/842)) ([fb0991c](https://github.com/yukazakiri/koakademy/commit/fb0991c60971e41e74ff54cac32d4624f5155c28))
* **finance:** allow institutions to configure recorded payment methods ([#843](https://github.com/yukazakiri/koakademy/issues/843)) ([83b43a8](https://github.com/yukazakiri/koakademy/commit/83b43a87529dd524de447f35be36f4dd1657ce7f))
* **finance:** support institution-defined tuition installment schedules ([#841](https://github.com/yukazakiri/koakademy/issues/841)) ([9d4d907](https://github.com/yukazakiri/koakademy/commit/9d4d907b0b322244b455e924584d753f1989cff3))


### Bug Fixes

* **academics:** make standing, honors, and at-risk criteria school-configurable ([#822](https://github.com/yukazakiri/koakademy/issues/822)) ([c54278e](https://github.com/yukazakiri/koakademy/commit/c54278e8dde49141594f4daefb9ef04d69b887a1))
* **ai:** calculate real room availability intervals with operating-hour and source disclosures ([#802](https://github.com/yukazakiri/koakademy/issues/802)) ([209756a](https://github.com/yukazakiri/koakademy/commit/209756a84a2a633ccbaa91e05151f7a64b81a7d8))
* **ai:** enforce create and update permissions per operation in student batch upsert ([#783](https://github.com/yukazakiri/koakademy/issues/783)) ([524ffd1](https://github.com/yukazakiri/koakademy/commit/524ffd1718199cd555a9cb7c55a04179de4097cf))
* **ai:** normalize student gender values in AI and MCP tools ([#808](https://github.com/yukazakiri/koakademy/issues/808)) ([8e75a31](https://github.com/yukazakiri/koakademy/commit/8e75a315608c5808e21c6bcf45874be8b052a64b))
* **ai:** report real at-risk signals, thresholds, and missing data honestly ([#801](https://github.com/yukazakiri/koakademy/issues/801)) ([5086929](https://github.com/yukazakiri/koakademy/commit/5086929ff3e6e224b5395a6816c8937ce7d5bfa8))
* **ai:** require birth date instead of fabricating age in AI and MCP student tools ([#810](https://github.com/yukazakiri/koakademy/issues/810)) ([28c5bf0](https://github.com/yukazakiri/koakademy/commit/28c5bf04d6b69d6cc15093cd19462f00be2931d1))
* **ai:** use school enrollment policy for unit-overload findings ([#761](https://github.com/yukazakiri/koakademy/issues/761)) ([e4521d7](https://github.com/yukazakiri/koakademy/commit/e4521d7549ac96dbbd9839298e4c8c1958886f91))
* **ai:** validate program assignments in AI and MCP student tools ([#784](https://github.com/yukazakiri/koakademy/issues/784)) ([d1d5b92](https://github.com/yukazakiri/koakademy/commit/d1d5b92e4a52171c5bc62561a94f9bf7573a782f))
* **api:** align class-enrollment status writes and filters with status model ([#780](https://github.com/yukazakiri/koakademy/issues/780)) ([39fa24a](https://github.com/yukazakiri/koakademy/commit/39fa24a0a44155181ebc280206ce1702c5171b66))
* **api:** correct grade distributions and passing rates in class statistics ([#833](https://github.com/yukazakiri/koakademy/issues/833)) ([e0d8bd1](https://github.com/yukazakiri/koakademy/commit/e0d8bd12f4a329ad977712af4efd02ebe4b7c8b2))
* **api:** eager-load class enrollment relations and verifier ([#837](https://github.com/yukazakiri/koakademy/issues/837)) ([2e3f567](https://github.com/yukazakiri/koakademy/commit/2e3f567786dfacced17142d3db4c52493054ca10))
* **api:** fix class-post attachment deletion and storage consistency ([#831](https://github.com/yukazakiri/koakademy/issues/831)) ([241a20f](https://github.com/yukazakiri/koakademy/commit/241a20f8be61575bcde15a2ae39f8f559098b805))
* **api:** make class-post delete, restore, and trashed API routes consistent ([#832](https://github.com/yukazakiri/koakademy/issues/832)) ([d73602a](https://github.com/yukazakiri/koakademy/commit/d73602a592d747f5f893085eb327923203c82a84))
* **assessments:** align modular surcharge rate display on PDFs and preview ([#794](https://github.com/yukazakiri/koakademy/issues/794)) ([cb9343f](https://github.com/yukazakiri/koakademy/commit/cb9343f32f1042266188ec0e4869dd2d07d0979c))
* **auth:** track provisioned passwords after mobile password reset ([#828](https://github.com/yukazakiri/koakademy/issues/828)) ([74e49cf](https://github.com/yukazakiri/koakademy/commit/74e49cfcf892e11a8c4a672170dc7a5ebf30ba20))
* **calendar:** preserve local class times across DST transitions ([#793](https://github.com/yukazakiri/koakademy/issues/793)) ([4a0d84f](https://github.com/yukazakiri/koakademy/commit/4a0d84fb6abb20eedb07e6024e3fdb523ab7921d))
* **currency:** honor configured currency and minor units across finance and enrollment ([#821](https://github.com/yukazakiri/koakademy/issues/821)) ([aba6740](https://github.com/yukazakiri/koakademy/commit/aba67401c72f9d340bb8980f73130c66dff275fd))
* **deps:** restore master CI (revert [#762](https://github.com/yukazakiri/koakademy/issues/762) and fix parse5 GHSA-wp8c-jm64-5g84) ([#786](https://github.com/yukazakiri/koakademy/issues/786)) ([097a02c](https://github.com/yukazakiri/koakademy/commit/097a02c1bd4eb125d3843bfbddd3e703a02cfee2))
* **enrollment:** align applicant tracker outcome and portal activation eligibility ([#834](https://github.com/yukazakiri/koakademy/issues/834)) ([1179e7f](https://github.com/yukazakiri/koakademy/commit/1179e7ff131df6f61b764b0c71f7ef869741e437))
* **enrollment:** align continuing-enrollment options with configured year levels and selected term ([#840](https://github.com/yukazakiri/koakademy/issues/840)) ([19d48a4](https://github.com/yukazakiri/koakademy/commit/19d48a4b4ee7cfdd5955703202055cc3f977964f))
* **enrollment:** avoid unbounded class scans and per-class queries in public subject lookup ([#839](https://github.com/yukazakiri/koakademy/issues/839)) ([e80f095](https://github.com/yukazakiri/koakademy/commit/e80f095f497fb129df7a54994b7e99e76152d884))
* **enrollment:** calculate legacy auto-assigned applicant fees with shared fee rules ([#812](https://github.com/yukazakiri/koakademy/issues/812)) ([8d104bc](https://github.com/yukazakiri/koakademy/commit/8d104bc0bda38049787693f33a05d44ca6798f33))
* **enrollment:** coordinate class seat reservations with shared locking and active-seat counting ([#816](https://github.com/yukazakiri/koakademy/issues/816)) ([db68f37](https://github.com/yukazakiri/koakademy/commit/db68f373eb53368c5c425af848a1a5af9a5a18a4))
* **enrollment:** derive college department from selected program and decouple browse filter ([#809](https://github.com/yukazakiri/koakademy/issues/809)) ([4fa94c1](https://github.com/yukazakiri/koakademy/commit/4fa94c18c907afeaf5fd371bce20756caf2a7fa5))
* **enrollment:** enforce blocking holds including null-school records on continuing enrollment ([#796](https://github.com/yukazakiri/koakademy/issues/796)) ([f45009a](https://github.com/yukazakiri/koakademy/commit/f45009a2f9a34a9e7ba5e61ce993ac8d1dd5ed64))
* **enrollment:** enforce per-type online enrollment feature flags on continuing submissions ([#797](https://github.com/yukazakiri/koakademy/issues/797)) ([26c079c](https://github.com/yukazakiri/koakademy/commit/26c079cf6c751aad67a308fa73e938dd11ebd741))
* **enrollment:** enforce registration windows and automatic late fees on public enrollment ([#806](https://github.com/yukazakiri/koakademy/issues/806)) ([c7eea3c](https://github.com/yukazakiri/koakademy/commit/c7eea3c998cdf3ccb19e562dd56521342b2e0a81))
* **enrollment:** gate FIFO migration on maintenance confirmation ([#773](https://github.com/yukazakiri/koakademy/issues/773)) ([d5481c4](https://github.com/yukazakiri/koakademy/commit/d5481c4e4dfdfa86e0fab3251d042307186eb28c))
* **enrollment:** honor fee policies on program shift transfers ([#818](https://github.com/yukazakiri/koakademy/issues/818)) ([7d6ab75](https://github.com/yukazakiri/koakademy/commit/7d6ab75be39e8d2f8691cb14423973ecb5081acc))
* **enrollment:** keep applicant document uploads consistent on failure and rollback ([#838](https://github.com/yukazakiri/koakademy/issues/838)) ([4382920](https://github.com/yukazakiri/koakademy/commit/4382920c2c4ad7c92c5d6a2e3960a0d76f636c94))
* **enrollment:** reject inactive programs in public applicant submissions ([#825](https://github.com/yukazakiri/koakademy/issues/825)) ([5d725e8](https://github.com/yukazakiri/koakademy/commit/5d725e867b74c3a83989861329a4a790591309d5))
* **enrollment:** resolve public enrollment policy context for authoritative submission term ([#814](https://github.com/yukazakiri/koakademy/issues/814)) ([fb9ef30](https://github.com/yukazakiri/koakademy/commit/fb9ef30fd6558076d84b1a9d6440ce429b13bf5d))
* **enrollment:** restrict legacy applicant class assignment to exact school, term, program, and subject ([#811](https://github.com/yukazakiri/koakademy/issues/811)) ([501ebc1](https://github.com/yukazakiri/koakademy/commit/501ebc116ded404b6f6254dc21f280ef808c0cc5))
* **enrollment:** roll back public enrollments when legacy tuition creation fails ([#813](https://github.com/yukazakiri/koakademy/issues/813)) ([e0fe849](https://github.com/yukazakiri/koakademy/commit/e0fe8493dce176c867b79f05bba1780ab7f928c3))
* **enrollment:** serialize public applicant duplicate checks under school sequence lock ([#817](https://github.com/yukazakiri/koakademy/issues/817)) ([2baaf3c](https://github.com/yukazakiri/koakademy/commit/2baaf3cc03e5fa87dec2bf6d14bf9fb4274bbb5e))
* **enrollment:** use pinned billing policy for continuing-enrollment subject fees and quotes ([#815](https://github.com/yukazakiri/koakademy/issues/815)) ([dca3dc7](https://github.com/yukazakiri/koakademy/commit/dca3dc7dd26c1173126736fb83069a292cfcec8d))
* **enrollment:** validate class and term compatibility for waitlist assignments ([#781](https://github.com/yukazakiri/koakademy/issues/781)) ([7135ae9](https://github.com/yukazakiri/koakademy/commit/7135ae9a994659b0afbe6262c89d887506447890))
* **faculty-api:** keep mobile attendance session summary consistent atomically ([#836](https://github.com/yukazakiri/koakademy/issues/836)) ([0e11a37](https://github.com/yukazakiri/koakademy/commit/0e11a377f87f2d5549d20a49db8887b769771d32))
* **faculty:** batch class post counts and bound attendance record loading ([#835](https://github.com/yukazakiri/koakademy/issues/835)) ([a150fcc](https://github.com/yukazakiri/koakademy/commit/a150fcc10096b858e06defa8bb21bba3fb8a9ae5))
* **fees:** stop deriving miscellaneous fees from curriculum-year defaults ([#804](https://github.com/yukazakiri/koakademy/issues/804)) ([ee06b1b](https://github.com/yukazakiri/koakademy/commit/ee06b1b464990a6fbacc8999cfb8269d190a7a73))
* **filament:** honor the configured staff ID sequence in Filament faculty creation ([#830](https://github.com/yukazakiri/koakademy/issues/830)) ([b14ece8](https://github.com/yukazakiri/koakademy/commit/b14ece8d69d928e6062e26ddec8787b396126311))
* **finance:** attribute transactions by explicit academic periods ([#819](https://github.com/yukazakiri/koakademy/issues/819)) ([5db641a](https://github.com/yukazakiri/koakademy/commit/5db641a820bdcbef49e4800aa630a0c3db5dbdd6))
* **finance:** share currency formatter, default payment method, and configured year-level checks ([#847](https://github.com/yukazakiri/koakademy/issues/847)) ([8a5a56d](https://github.com/yukazakiri/koakademy/commit/8a5a56d49e2a56f5b4782cfff3f8460400bf274d))
* **grades:** apply active grading policy to all enrollment API writes ([#779](https://github.com/yukazakiri/koakademy/issues/779)) ([eb43468](https://github.com/yukazakiri/koakademy/commit/eb434687380d5b6306b3ef02e48a2dcadf151468))
* **grades:** honor configured bounds, thresholds, and direction in transfer-grade conversion ([#803](https://github.com/yukazakiri/koakademy/issues/803)) ([471b8a0](https://github.com/yukazakiri/koakademy/commit/471b8a06e16941a52e570d933c281c0e5874c66e))
* **help:** use institution-provided contact details on the support page ([#824](https://github.com/yukazakiri/koakademy/issues/824)) ([c728dfc](https://github.com/yukazakiri/koakademy/commit/c728dfc2f5e6efdeb288680d48f41eb7cf323926))
* **legal:** make legal notices and enrollment consent deployment-specific ([#792](https://github.com/yukazakiri/koakademy/issues/792)) ([8a8ee45](https://github.com/yukazakiri/koakademy/commit/8a8ee45a9de27fe4efd3df82c4d71ba8cf018b6d))
* **mcp:** capture school context and accurate outcomes in batch student upsert ([#782](https://github.com/yukazakiri/koakademy/issues/782)) ([03d93f1](https://github.com/yukazakiri/koakademy/commit/03d93f1c33796104817e55b35c699e1364bc2bfa))
* **privacy:** make external avatar lookups opt-in ([#790](https://github.com/yukazakiri/koakademy/issues/790)) ([a37e545](https://github.com/yukazakiri/koakademy/commit/a37e5453e4180f4a9d8df0880daaeef3fa41762f))
* **privacy:** make external Google Fonts opt-in ([#791](https://github.com/yukazakiri/koakademy/issues/791)) ([5a6dce3](https://github.com/yukazakiri/koakademy/commit/5a6dce30e2853ce65a0f256cdbcc33ca92b32c15))
* **scheduling:** honor operating hours and avoid clamping out-of-range meetings ([#805](https://github.com/yukazakiri/koakademy/issues/805)) ([4bf0c22](https://github.com/yukazakiri/koakademy/commit/4bf0c226a2f98a403cab9c0a7fff8eedcb8e8329))
* **security:** enforce school boundaries for privileged class-post API access ([#770](https://github.com/yukazakiri/koakademy/issues/770)) ([cbc4aa1](https://github.com/yukazakiri/koakademy/commit/cbc4aa17a91676a9a5fade0adafd318362eaaffb))
* **security:** invalidate pending MFA challenges on revocation or reset ([#769](https://github.com/yukazakiri/koakademy/issues/769)) ([e1f4e04](https://github.com/yukazakiri/koakademy/commit/e1f4e040e97279d817178ab69a5b0460201637ac))
* **security:** make signup OTP attempt counting atomic under concurrency ([#776](https://github.com/yukazakiri/koakademy/issues/776)) ([40dfa97](https://github.com/yukazakiri/koakademy/commit/40dfa97b1d9154d27617397b5b6c8c049ed14fcf))
* **security:** prevent finalized or verified grade edits via enrollment API ([#778](https://github.com/yukazakiri/koakademy/issues/778)) ([04356e6](https://github.com/yukazakiri/koakademy/commit/04356e619405c0449500adb8bb0c0e3c00190f0a))
* **security:** recover PHP and npm dependency audits ([#844](https://github.com/yukazakiri/koakademy/issues/844)) ([c855d3e](https://github.com/yukazakiri/koakademy/commit/c855d3ed8a8464436b578b9a658c36e98ddb27db))
* **security:** require proof of identity for public continuing enrollment ([#766](https://github.com/yukazakiri/koakademy/issues/766)) ([3f6bc6b](https://github.com/yukazakiri/koakademy/commit/3f6bc6b69def394d9e76db61f74727fa5ce78d4c))
* **security:** require recent authentication before adding a passkey ([#771](https://github.com/yukazakiri/koakademy/issues/771)) ([1849320](https://github.com/yukazakiri/koakademy/commit/1849320568817cec1ac304a34f5c7864a0290061))
* **security:** scope continuing-enrollment notifications to authorized school staff ([#768](https://github.com/yukazakiri/koakademy/issues/768)) ([e552145](https://github.com/yukazakiri/koakademy/commit/e5521455c5205a1d1d1da086a58d992ea41dd938))
* **security:** scope mobile attendance schedules to faculty class ([#777](https://github.com/yukazakiri/koakademy/issues/777)) ([ccbb7e0](https://github.com/yukazakiri/koakademy/commit/ccbb7e0d42e2b66aff073cd32af63763dffdbc79))
* **security:** stop disclosing student IDs in public duplicate errors ([#767](https://github.com/yukazakiri/koakademy/issues/767)) ([fb82553](https://github.com/yukazakiri/koakademy/commit/fb82553580db3f5c6c091bc7a0cb584ac3c6e5e7))
* **security:** support passkey-only MFA in mobile authentication ([#785](https://github.com/yukazakiri/koakademy/issues/785)) ([cf9ae65](https://github.com/yukazakiri/koakademy/commit/cf9ae657d3b17363ff041f6c583d5505f4d020a3))
* **security:** update PKI framework and restore PHP 8.5 FPM compatibility ([#807](https://github.com/yukazakiri/koakademy/issues/807)) ([bfdf70e](https://github.com/yukazakiri/koakademy/commit/bfdf70e0c4f8642a02429bae8f5739865a8f15a7))
* **security:** validate selected school when guest session authenticates ([#765](https://github.com/yukazakiri/koakademy/issues/765)) ([e915c41](https://github.com/yukazakiri/koakademy/commit/e915c415ae5544abb1833b6219dd5bd58b9b858a))
* **security:** verify and reauthenticate account email changes ([#772](https://github.com/yukazakiri/koakademy/issues/772)) ([4dcb7a4](https://github.com/yukazakiri/koakademy/commit/4dcb7a48b72a32eaadd3e2b1b542469b0936944f))
* **setup:** remove fixed academic-year defaults from setup ([#826](https://github.com/yukazakiri/koakademy/issues/826)) ([6cbc7dc](https://github.com/yukazakiri/koakademy/commit/6cbc7dc588f6a2720790b26443af31a15ec1f04d))
* **signup:** do not confuse faculty and student record IDs during signup ([#827](https://github.com/yukazakiri/koakademy/issues/827)) ([cd6c7a4](https://github.com/yukazakiri/koakademy/commit/cd6c7a46d5ec96034b6cb168f2cd6b42a4eaf85f))
* **soa:** remove fixed Philippine heading from statement preview ([#823](https://github.com/yukazakiri/koakademy/issues/823)) ([e87e222](https://github.com/yukazakiri/koakademy/commit/e87e2222d034079e3c1e588a373d1c1c198a5ccb))
* **students:** avoid defaulting quick-created students to male ([#795](https://github.com/yukazakiri/koakademy/issues/795)) ([83beaf7](https://github.com/yukazakiri/koakademy/commit/83beaf712c1722a30b1b6d757e7b493b30d3d3d4))
* **students:** honor configured citizenship and nationality defaults ([#800](https://github.com/yukazakiri/koakademy/issues/800)) ([ba8efbd](https://github.com/yukazakiri/koakademy/commit/ba8efbdcaa29ce3bffb94b71d137fb06ab7b51b8))
* **students:** preserve selected income basis across enrollment, admin edits, and exports ([#799](https://github.com/yukazakiri/koakademy/issues/799)) ([a70cade](https://github.com/yukazakiri/koakademy/commit/a70cadebe1028d66a2cce9b58dd48d7aca1a1dd6))
* **terms:** align supported academic terms 1, 2, and 3 across workflows ([#820](https://github.com/yukazakiri/koakademy/issues/820)) ([1be13b5](https://github.com/yukazakiri/koakademy/commit/1be13b5b1df3beba6bf3c30f7cee560924d841bd))
* **workbook:** allow non-Philippine profile values in registrar workbook imports ([#829](https://github.com/yukazakiri/koakademy/issues/829)) ([6184e17](https://github.com/yukazakiri/koakademy/commit/6184e176329970c2730a2949103cd54007631f47))


### Build System

* **deps:** bump the composer-minor group across 1 directory with 11 updates ([#788](https://github.com/yukazakiri/koakademy/issues/788)) ([6d66a42](https://github.com/yukazakiri/koakademy/commit/6d66a42ff281e86b8702c43a19da7ed3195033f0))
* **deps:** bump the composer-patch group across 1 directory with 9 updates ([#787](https://github.com/yukazakiri/koakademy/issues/787)) ([22caa94](https://github.com/yukazakiri/koakademy/commit/22caa94df4b4f5b69bdbd85fde0c9a07d0c71b2b))
* **deps:** bump the docker-base-images group across 1 directory with 4 updates ([#690](https://github.com/yukazakiri/koakademy/issues/690)) ([fcae126](https://github.com/yukazakiri/koakademy/commit/fcae126868387a7f05f619ef8da49227149d629f))
* **deps:** bump the koakademy-modules group with 6 updates ([#762](https://github.com/yukazakiri/koakademy/issues/762)) ([abcdf84](https://github.com/yukazakiri/koakademy/commit/abcdf84b3fce8d8b57c12641e9ac20a31247ab8d))


### Documentation

* clarify KoAkademy beta usage and agentic SIS roadmap ([#756](https://github.com/yukazakiri/koakademy/issues/756)) ([3924e28](https://github.com/yukazakiri/koakademy/commit/3924e28f2d665dd4330c332044f2948783ca5881))
* refresh canonical KoAkademy documentation against current code ([#846](https://github.com/yukazakiri/koakademy/issues/846)) ([ddaf4da](https://github.com/yukazakiri/koakademy/commit/ddaf4da8ad8b39b0fc09426df4ae20c8ba605c46))
* rewrite KoAkademy as a task-oriented documentation handbook ([#848](https://github.com/yukazakiri/koakademy/issues/848)) ([ef4eb1f](https://github.com/yukazakiri/koakademy/commit/ef4eb1f13544755991c3a6b600e3c69482bc031d))

## [1.37.0](https://github.com/yukazakiri/koakademy/compare/v1.36.0...v1.37.0) (2026-12-21)


### Features

* **api:** add public website bridge endpoints and enrollment deep-link preselection ([#746](https://github.com/yukazakiri/koakademy/issues/746)) ([803973a](https://github.com/yukazakiri/koakademy/commit/803973acb1e6a70d1172d3bfadb638e5fd5e379a))
* **dashboard:** serve live desks with scoped caching ([#744](https://github.com/yukazakiri/koakademy/issues/744)) ([fd00899](https://github.com/yukazakiri/koakademy/commit/fd008995b293071de0142035333fcc6076bc5278))
* **mcp:** add dynamic module agent bridge, contributor SDK, CLI tools, and EnterpriseReporting MCP ([#760](https://github.com/yukazakiri/koakademy/issues/760)) ([06b080f](https://github.com/yukazakiri/koakademy/commit/06b080f20dd96871b703bc72e66b07b86fb81dd8))
* **mcp:** implement Phase 0 MCP Extension SDK, registry audit fixes, and OnlineResources pilot tests ([#752](https://github.com/yukazakiri/koakademy/issues/752)) ([90ed160](https://github.com/yukazakiri/koakademy/commit/90ed16047af58f689c0bcf5e54937919f4c958a8))
* **modules:** one-click signed runtime extension installer with rollback and asset serving ([#758](https://github.com/yukazakiri/koakademy/issues/758)) ([668ad4a](https://github.com/yukazakiri/koakademy/commit/668ad4acb9bbe7c451550e5786475684e88581cb))
* **modules:** zero-restart marketplace activation and self-hoster deploy controls ([#757](https://github.com/yukazakiri/koakademy/issues/757)) ([ee92622](https://github.com/yukazakiri/koakademy/commit/ee92622106b5c82189fc35662ab4843e1020d821))


### Bug Fixes

* **auth:** restore admin password sign-in and passkey registration ([#759](https://github.com/yukazakiri/koakademy/issues/759)) ([d4b9f97](https://github.com/yukazakiri/koakademy/commit/d4b9f97e99022c2fd7405301c53c112074d79a13))
* **calendar:** reconcile Google Calendar sync by stable event identity ([#741](https://github.com/yukazakiri/koakademy/issues/741)) ([bfcc88f](https://github.com/yukazakiri/koakademy/commit/bfcc88ff93fbd3c06a7008d5701d0f52f4b76cd8))
* **calendar:** scope calendar feed periods to the feed owner ([#740](https://github.com/yukazakiri/koakademy/issues/740)) ([70a2c10](https://github.com/yukazakiri/koakademy/commit/70a2c1023ae99bcc854204c21e028e57b464aa81))
* **enrollment:** clarify academic clearance and payment due ([#751](https://github.com/yukazakiri/koakademy/issues/751)) ([b4a6836](https://github.com/yukazakiri/koakademy/commit/b4a6836e67653300ed4ce53775314e2e3fbc9688))
* **enrollment:** preserve fractional course fees ([#750](https://github.com/yukazakiri/koakademy/issues/750)) ([c573222](https://github.com/yukazakiri/koakademy/commit/c573222a7d8f5535de85dd073be4afe322ed5bcd))
* **enrollments:** paginate waitlist queues and scope bulk auto-assign ([#748](https://github.com/yukazakiri/koakademy/issues/748)) ([0cf54d5](https://github.com/yukazakiri/koakademy/commit/0cf54d5cdc69682dc1e71ddcc556a68fbbfa5c63))
* **enrollments:** restrict waitlist queue access ([#749](https://github.com/yukazakiri/koakademy/issues/749)) ([27232f6](https://github.com/yukazakiri/koakademy/commit/27232f6a210a762b8d1e60d4fc979a6fa1efee9b))
* **reporting:** expose Sanctum active-jobs API routes and include api_download_url ([c057fb4](https://github.com/yukazakiri/koakademy/commit/c057fb42456019bf6e0b3968287f47e551ea4adf))
* **timetable:** include all scheduled days and times in student timetable PDFs ([#739](https://github.com/yukazakiri/koakademy/issues/739)) ([2199def](https://github.com/yukazakiri/koakademy/commit/2199def898435b9c87e1adddfa2cf66ed86e8c87))
* **waitlists:** preserve FIFO ordering and uniqueness ([#745](https://github.com/yukazakiri/koakademy/issues/745)) ([8ea837a](https://github.com/yukazakiri/koakademy/commit/8ea837a011bacb5e5d590a59ad494b2a9d612c09))


### Styles

* **admin:** fix Pint class element ordering ([#742](https://github.com/yukazakiri/koakademy/issues/742)) ([deebfbe](https://github.com/yukazakiri/koakademy/commit/deebfbe0e71977ef2cd3b06e41631f4b0dbe298f))


### Maintenance

* **deps:** bump koakademy/announcement to v1.2.0 ([#747](https://github.com/yukazakiri/koakademy/issues/747)) ([943b16d](https://github.com/yukazakiri/koakademy/commit/943b16d828d0edcb460559f458efb567316d5fe4))
* **livewire:** modernize config, components, and views for Livewire 4.4 ([#755](https://github.com/yukazakiri/koakademy/issues/755)) ([2e344ac](https://github.com/yukazakiri/koakademy/commit/2e344ac4592f7971a77fed2cc2b816c91e036627))
* **modules:** bump koakademy/online-resources to v1.4.0 with MCP tools ([#754](https://github.com/yukazakiri/koakademy/issues/754)) ([dba949f](https://github.com/yukazakiri/koakademy/commit/dba949fdcd153a052a51531283426303c2e27658))
* **modules:** rotate official module registry public key to CI-managed key ([#753](https://github.com/yukazakiri/koakademy/issues/753)) ([9abf989](https://github.com/yukazakiri/koakademy/commit/9abf989e8742d90022a67581ca8270f01b737c0e))

## [1.36.0](https://github.com/yukazakiri/koakademy/compare/v1.35.0...v1.36.0) (2026-12-15)


### Features

* **api:** add class grade publication status ([#726](https://github.com/yukazakiri/koakademy/issues/726)) ([b3b1f45](https://github.com/yukazakiri/koakademy/commit/b3b1f455caac04b4f277a4a5c4b2018a69209032))
* **api:** add Desktop API parity for student workflows, documents hub, duplicates, and PDFs ([d75ea95](https://github.com/yukazakiri/koakademy/commit/d75ea95b89e1eaf5b8f52faaff519e209f5f1d3c))
* **api:** add multi-term cashier context and itemized receipt paymen… ([#732](https://github.com/yukazakiri/koakademy/issues/732)) ([e69ef0a](https://github.com/yukazakiri/koakademy/commit/e69ef0ae4c5c247b9540913d44a3afce3719f0a2))
* **api:** add tenant-scoped desktop delta sync endpoint and conditional ETag middleware ([9ea9227](https://github.com/yukazakiri/koakademy/commit/9ea92273326ab12526af3b0b8dc2b934655c1ea3))
* **api:** add unified Scout admin search endpoint and tenant-scoped Meilisearch fields ([05d8036](https://github.com/yukazakiri/koakademy/commit/05d803643457d96d05b0d9ec8d484e3e1ccabdff))
* **api:** advertise desktop workflow capabilities ([#730](https://github.com/yukazakiri/koakademy/issues/730)) ([eca538e](https://github.com/yukazakiri/koakademy/commit/eca538ede9e13351402e27cedc3691af20ff9dc1))
* **api:** expose authoritative student checklist grades and grading config ([90534e9](https://github.com/yukazakiri/koakademy/commit/90534e9a8b31cc35a64a4c65b6b325afa7d576fa))
* **api:** expose role-scoped admin dashboard desks, monitoring, and reporting studio endpoints ([#735](https://github.com/yukazakiri/koakademy/issues/735)) ([8b9c9d1](https://github.com/yukazakiri/koakademy/commit/8b9c9d1eadd5bf2caa966c746b9ec52c7dd2a9c4))
* **api:** preview document reminder recipients ([#727](https://github.com/yukazakiri/koakademy/issues/727)) ([fa25aa3](https://github.com/yukazakiri/koakademy/commit/fa25aa3a196a1d2009298b42332f496751837b45))
* **api:** provision student portal accounts in bulk ([#728](https://github.com/yukazakiri/koakademy/issues/728)) ([3e921b6](https://github.com/yukazakiri/koakademy/commit/3e921b694b2a32ab28272691beef2acb61432527))
* **classes:** add program/subject edit API and full class/schedule audit logging ([3687912](https://github.com/yukazakiri/koakademy/commit/36879125d1c7d227a557691f598e9551bd9bb3ba))
* **grading:** add Fluent Action Deck checklist, transparent GWA breakdown, grading settings API, and full audit logging ([c0a93c2](https://github.com/yukazakiri/koakademy/commit/c0a93c265ee404b827e5e1a905f9f1804f5e942e))
* **library:** wire research integrity routes in Ziggy and add verification feature tests ([#712](https://github.com/yukazakiri/koakademy/issues/712)) ([7780106](https://github.com/yukazakiri/koakademy/commit/7780106275e85bdc2576efd2944b3e71ad004e20))
* **mcp:** harden MCP security and add agent-guided admin analytics, faculty, and student suites ([#736](https://github.com/yukazakiri/koakademy/issues/736)) ([bcac39f](https://github.com/yukazakiri/koakademy/commit/bcac39f7cdd110226dac844618d82860f19786d0))
* **presence:** track desktop client presence and enrich IT monitor telemetry ([7daae53](https://github.com/yukazakiri/koakademy/commit/7daae53bdf49f82a5b1e0ead6fd77c68014fdd46))


### Bug Fixes

* **api:** bind POS payments to an explicit assessment ([#729](https://github.com/yukazakiri/koakademy/issues/729)) ([1546ef7](https://github.com/yukazakiri/koakademy/commit/1546ef782802e16d3ef36087f21182174b846206))
* **api:** honor the selected bulk year level ([#725](https://github.com/yukazakiri/koakademy/issues/725)) ([0b2bc64](https://github.com/yukazakiri/koakademy/commit/0b2bc64e64313f895b85231c1f0b49d7d7fa4a20))
* **api:** scope Desktop classes and schedules to the selected term ([#724](https://github.com/yukazakiri/koakademy/issues/724)) ([8aa6e56](https://github.com/yukazakiri/koakademy/commit/8aa6e56010e067847fcded38ac026d244ce99b2c))
* **api:** support desktop historical subject saves ([#723](https://github.com/yukazakiri/koakademy/issues/723)) ([0b13032](https://github.com/yukazakiri/koakademy/commit/0b130326e3559737a01ba7a05cb94661b5c8ce5c))
* **checklist:** count all curriculum subjects and show 0 units for failed college subjects ([9a01f3c](https://github.com/yukazakiri/koakademy/commit/9a01f3cdc06ed7ab2926322f9076bd23e6cdebf1))
* **deps:** patch Laminas Diactoros for rolling builds ([#731](https://github.com/yukazakiri/koakademy/issues/731)) ([99ec066](https://github.com/yukazakiri/koakademy/commit/99ec06698b041cb5399815326351ec551381d77b))
* **tests:** align documentation route assertions with PR [#738](https://github.com/yukazakiri/koakademy/issues/738) and pin enrollment cart subject units ([641fc9d](https://github.com/yukazakiri/koakademy/commit/641fc9d0ca28e0618e7d79b0d15a0fd07bcfe960))


### Performance Improvements

* **api:** eliminate admin N+1 storms, middleware disk scans, and term filter bugs ([05823e0](https://github.com/yukazakiri/koakademy/commit/05823e0b7e126faab674820d301e93533b545d6a))


### Build System

* **deps:** bump the composer-minor group with 9 updates ([#734](https://github.com/yukazakiri/koakademy/issues/734)) ([b387388](https://github.com/yukazakiri/koakademy/commit/b387388a46219262b251d0fe4199286d1c1ff03b))
* **deps:** bump the composer-patch group across 1 directory with 6 updates ([#737](https://github.com/yukazakiri/koakademy/issues/737)) ([ddcb7a8](https://github.com/yukazakiri/koakademy/commit/ddcb7a8be5ff43e7f65ed5cfad98232df83591e3))


### Documentation

* **mcp:** document full persona-scoped MCP capabilities, tools, UI apps, and prompts ([994f3b3](https://github.com/yukazakiri/koakademy/commit/994f3b3da37f715a5bf9da1c655fd4e555a43af2))
* organize KoAkademy guides around reader tasks ([#738](https://github.com/yukazakiri/koakademy/issues/738)) ([a0beb31](https://github.com/yukazakiri/koakademy/commit/a0beb311a853051e1249443677c3216599a2385b))

## [1.35.0](https://github.com/yukazakiri/koakademy/compare/v1.34.0...v1.35.0) (2026-12-10)


### Features

* **api:** add desktop admin bootstrap and context switching endpoints ([bb91ca3](https://github.com/yukazakiri/koakademy/commit/bb91ca38b4fad9f18905d34e875b5591180ffaed))
* **api:** add full Sanctum enrollment management endpoints for desktop ([f048134](https://github.com/yukazakiri/koakademy/commit/f0481348aa1e48db205e26770c91f70e669403e0))
* **api:** add full Sanctum student management endpoints for desktop ([7afbfc5](https://github.com/yukazakiri/koakademy/commit/7afbfc5a65f9f96272ea8b065fae80820bd866f4))
* **api:** align desktop enrollment endpoints with full KoAkademy workflow and operations ([5d69c39](https://github.com/yukazakiri/koakademy/commit/5d69c397c1e8da5ddb7c4dc90ea520f660dcca6d))
* **api:** include structured class schedules in desktop enrollment endpoints ([46f6b66](https://github.com/yukazakiri/koakademy/commit/46f6b66468d4eca23f14bf3910a3a336bdb81eb2))
* **api:** sync offline student profile edits safely ([#721](https://github.com/yukazakiri/koakademy/issues/721)) ([eaec0e5](https://github.com/yukazakiri/koakademy/commit/eaec0e53d715c429d15477ffb1ba9f9b03bc4068))
* **auth:** support RFC 8252 desktop loopback callback for social OAuth ([f55a1cd](https://github.com/yukazakiri/koakademy/commit/f55a1cd03ea98a4a14340e2d99599b173771c65d))
* **enrollments:** add admin documents API, QR verification, and auditable document template provider ([ca03d07](https://github.com/yukazakiri/koakademy/commit/ca03d073693f14ce1426b6c663702de7886647a6))
* **enrollments:** support custom subject units and full v1 admin enrollment edit API ([279ec26](https://github.com/yukazakiri/koakademy/commit/279ec264b8831a34d23d598b26fef27c2d4124aa))


### Build System

* **deps:** bump the composer-minor group across 1 directory with 15 updates ([#718](https://github.com/yukazakiri/koakademy/issues/718)) ([efe18a2](https://github.com/yukazakiri/koakademy/commit/efe18a2e7f9cdb125d929eabf8b5b351ff0e3d95))
* **deps:** bump the composer-patch group across 1 directory with 7 updates ([#715](https://github.com/yukazakiri/koakademy/issues/715)) ([13e4567](https://github.com/yukazakiri/koakademy/commit/13e4567da29d574d4fcdd1216f501dbe550b62cb))


### Documentation

* **api:** document admin enrollment, documents, and template provider APIs ([967740d](https://github.com/yukazakiri/koakademy/commit/967740deabebe327f82ac5463a7f7ac38d2ac146))


### Tests

* **api:** assert exact desktop enrollment operations JSON contracts ([802e15a](https://github.com/yukazakiri/koakademy/commit/802e15acb65328e52749751814ea4ebdd069d9e3))

## [1.34.0](https://github.com/yukazakiri/koakademy/compare/v1.33.0...v1.34.0) (2026-12-07)


### Features

* **alumni:** add Alumni Mode, Registrar Credential Requests, Student Services portal, and Events Manager ([4ccad9e](https://github.com/yukazakiri/koakademy/commit/4ccad9e987824d42186478da6476ca3091a99d5b))
* **api:** enrich student portal finance payload with fees, partial installments, allocations, clearance, and holds ([b77c5b7](https://github.com/yukazakiri/koakademy/commit/b77c5b700d2e59128105776f5c2a51ecd8d68eda))
* **api:** expose semester start and end dates on student portal payload ([c2ff7b3](https://github.com/yukazakiri/koakademy/commit/c2ff7b3e9d7c7ff44e12660c8bde9fed9f49d579))
* **student:** add continuing student re-enrollment options and submission API ([4cec109](https://github.com/yukazakiri/koakademy/commit/4cec109f483455401ec9c0efca03725910d88385))
* **student:** resolve authoritative current-term enrollment state across portal API, web dashboard, and digital ID ([63ff0b8](https://github.com/yukazakiri/koakademy/commit/63ff0b89a683563b25d375b9f8816a38e47dff51))


### Bug Fixes

* **class-posts:** enforce student audience and draft visibility ([#713](https://github.com/yukazakiri/koakademy/issues/713)) ([bc72ed2](https://github.com/yukazakiri/koakademy/commit/bc72ed2e70962e4e021be7137cb03e92c29cceed))
* **deps:** update pki-framework, cbor-php, and webauthn-lib for security advisories ([6fd73c4](https://github.com/yukazakiri/koakademy/commit/6fd73c44bd08b70c9655cf223c5ae559aa7037a6))
* **enrollment:** fix assessment PDF downloads and hide mobile nav on print preview ([#717](https://github.com/yukazakiri/koakademy/issues/717)) ([c023e4d](https://github.com/yukazakiri/koakademy/commit/c023e4de7b91ce057b31e225e3a37a35d91d4b18))
* **enrollment:** restore missing transaction type column ([#714](https://github.com/yukazakiri/koakademy/issues/714)) ([1fa5559](https://github.com/yukazakiri/koakademy/commit/1fa5559d229604185fe503b0bbd4bf3a97153d09))
* **presence:** refresh active Mobile and Web user versions in real time and add admin presence API ([97e93ed](https://github.com/yukazakiri/koakademy/commit/97e93edda9c681c236d99d9cf588b8471f266da5))
* **security:** prevent student email takeover and revoke peer tokens on email change ([d51119e](https://github.com/yukazakiri/koakademy/commit/d51119ee0663cfde9df5866612d2e4d245a34954))
* **student:** refine unenrolled enrollment copy and status section labels ([61a949d](https://github.com/yukazakiri/koakademy/commit/61a949d9868e665a41c2182d51e8b46d17f5b823))


### Performance Improvements

* **api:** batch student portal queries and add route rate limiting ([6316e7b](https://github.com/yukazakiri/koakademy/commit/6316e7bc52e8c829101acf6bdfa64120851c3aab))

## [1.33.0](https://github.com/yukazakiri/koakademy/compare/v1.32.0...v1.33.0) (2026-12-04)


### Features

* **library:** upgrade `koakademy/library-system` to `v1.6.0` with full Integrated Library System capabilities:
  * **Security, Data Integrity & Host Integration:** added `ResearchPaperPolicy`, enforced admin controller policies, tightened `Librarian` permissions in `RolesSeeder`, moved research documents to private storage, added multi-school (`BelongsToSchool`) scoping, paginated admin tables, and unified module visibility gating across admin navigation and mobile config.
  * **Copy-Level Inventory & Circulation Desk:** added individual physical `BookCopy` barcode/accession tracking, multi-author support, configurable `CirculationPolicy` and `LibraryFine` ledger, QR/barcode Circulation Desk with Digital ID verification, and direct `StudentHold` (`office = 'library'`) clearance placement and auto-release.
  * **Patron OPAC, Holds, Self-Service & Research Repository:** exposed live shelf availability and 1-click academic citations (APA/MLA/Chicago/BibTeX), FIFO holds & pickup expiration queues, Patron **My Library** self-service renewal portal, public/campus Research & Theses Repository with student self-submission and review workflow, and daily scheduled library notifications (`library:process-notifications`).
  * **Reader Upgrade, Cataloging Tools, Reading Lists & Mobile API:** upgraded the PDF.js reader with selectable TextLayer, PDF Outline (TOC), cancellable chunked search with snippets, two-page spread, and synced study notes; added ISBN auto-cataloging (Open Library / Google Books), CSV & MARC21 import/export, printable barcode/spine labels, shelf stocktaking audit mode, Course Reading Lists / Reserves, Trash & Restore management, and Sanctum Mobile API endpoints (`/api/v1/library/*`).

## [1.32.0](https://github.com/yukazakiri/koakademy/compare/v1.31.0...v1.32.0) (2026-11-29)


### Features

* **auth:** harden authentication security, 2FA, magic links, and profile security UX ([#606](https://github.com/yukazakiri/koakademy/issues/606)) ([f6bbe5f](https://github.com/yukazakiri/koakademy/commit/f6bbe5f03deeb7937b4849fbcec90277eb7c77b3))
* **classes:** unified hybrid student roster & schedule management workspace ([#612](https://github.com/yukazakiri/koakademy/issues/612)) ([ec245fd](https://github.com/yukazakiri/koakademy/commit/ec245fd967e3217994125e82901f67e2947da3e1))
* **dev:** streamline cross-machine OSS contributor onboarding (Phase 2) ([#586](https://github.com/yukazakiri/koakademy/issues/586)) ([dc73125](https://github.com/yukazakiri/koakademy/commit/dc731250e73c8c30c95da546e7adbcf75c10f1db))
* **enrollments:** redesign edit/create workbenches with ReUI and harden backend integrity ([#608](https://github.com/yukazakiri/koakademy/issues/608)) ([3b7ee24](https://github.com/yukazakiri/koakademy/commit/3b7ee240930d9c95d7b31a9dab5e099d5a8909f9))
* **enrollments:** redesign view page with Style C Lifecycle Hub, Style A Command Dossier, and backend hardening ([#610](https://github.com/yukazakiri/koakademy/issues/610)) ([50beb0f](https://github.com/yukazakiri/koakademy/commit/50beb0f8d1825f14065a824ae798fe9b43ea1720))
* **enrollments:** redesign workspace and add complete enrollment management suite ([#607](https://github.com/yukazakiri/koakademy/issues/607)) ([c7a2b22](https://github.com/yukazakiri/koakademy/commit/c7a2b22cff36f9f5c2facab9cab9d9b1691278a0))
* **library:** upgrade koakademy/library-system to v1.2.0 with open eBook reading ([023f675](https://github.com/yukazakiri/koakademy/commit/023f675b5001b2d2472d2ca8da3771cba26a98a9))
* **modules:** integrate koakademy/online-resources and rotate official registry key ([#600](https://github.com/yukazakiri/koakademy/issues/600)) ([33dcc51](https://github.com/yukazakiri/koakademy/commit/33dcc51bed5fcd6a73df4eaed1d7cfb79609203f))
* **online-resources:** auto-fill link title from URL metadata (v1.1.0) ([#602](https://github.com/yukazakiri/koakademy/issues/602)) ([e9ec4ce](https://github.com/yukazakiri/koakademy/commit/e9ec4ce5cfa571825f8df697ff778e3e1b1f5959))
* **online-resources:** upgrade to v1.2.0 with bug fixes, WCAG 2.1 AA accessibility, and student mobile UX ([#603](https://github.com/yukazakiri/koakademy/issues/603)) ([a523ed2](https://github.com/yukazakiri/koakademy/commit/a523ed2d5199513e0594122f4edd365adb8c93f5))
* **online-resources:** upgrade to v1.3.0 with customizable public hub websites, client-token themes, class hubs, and SSR SEO ([#604](https://github.com/yukazakiri/koakademy/issues/604)) ([a5d7fb4](https://github.com/yukazakiri/koakademy/commit/a5d7fb459e2a57ee46f6b0d1d1670ce8f75df6d5))
* **portal:** upgrade signup, enrollment workflows, self-service handoffs, registrar tools, and query performance ([#611](https://github.com/yukazakiri/koakademy/issues/611)) ([cce6457](https://github.com/yukazakiri/koakademy/commit/cce64575840c19f6a2f499359106fe17c1eba276))
* **scheduling:** add sync/async online modes and configurable conflict rules ([#595](https://github.com/yukazakiri/koakademy/issues/595)) ([0fa5631](https://github.com/yukazakiri/koakademy/commit/0fa5631a3f78de3fb6577209423db54232bb8fcc))
* **scheduling:** remaster administrator weekly schedule and board with sliding sheets, drag-and-drop, and context menus ([#601](https://github.com/yukazakiri/koakademy/issues/601)) ([9b7f51d](https://github.com/yukazakiri/koakademy/commit/9b7f51df1997d0833c21c1bbb42728ee40aa1952))
* **seo:** improve public portal search metadata ([42f660a](https://github.com/yukazakiri/koakademy/commit/42f660a6a6418b3bac75d44081459f6a08fbb784))
* **seo:** use school information in public metadata ([ee9fb48](https://github.com/yukazakiri/koakademy/commit/ee9fb486dd3f3bcf472eadaa5845e12115d9796e))
* **signup:** universal config-driven signup, international presets, document vault config, and faculty fast-track ([#613](https://github.com/yukazakiri/koakademy/issues/613)) ([53e78f2](https://github.com/yukazakiri/koakademy/commit/53e78f227aff219dcadf31f203e913b3e54751af))
* **students:** 3-surface student & documents workflow system with backend hardening ([#614](https://github.com/yukazakiri/koakademy/issues/614)) ([96e5d67](https://github.com/yukazakiri/koakademy/commit/96e5d67798cb0ff9e4a8e667b86a823aca23d46c))
* **updates:** enable zero-interruption rollouts and soft Inertia updates ([#605](https://github.com/yukazakiri/koakademy/issues/605)) ([e93ca19](https://github.com/yukazakiri/koakademy/commit/e93ca19a382da4f4e872bfa9c64cf3786cc36e72))


### Bug Fixes

* **admin:** replace native confirm/prompt dialogs with AlertDialog and Dialog ([#592](https://github.com/yukazakiri/koakademy/issues/592)) ([ec63373](https://github.com/yukazakiri/koakademy/commit/ec63373f10fe24cd35ef6b7c1a45be03e3355185))
* **auth:** restore Cloudflare visitor scheme and client IP ([#617](https://github.com/yukazakiri/koakademy/issues/617)) ([f1ec05e](https://github.com/yukazakiri/koakademy/commit/f1ec05ee219f076175c70cbbfd23d370524df17d))
* **auth:** restore email verification and secure magic links ([#616](https://github.com/yukazakiri/koakademy/issues/616)) ([0510d21](https://github.com/yukazakiri/koakademy/commit/0510d214d56d98a4a7922221bcf663eb0f0a8b5a))
* **deps:** update league/csv to 9.29.1 for security advisory ([73dbbc8](https://github.com/yukazakiri/koakademy/commit/73dbbc82b42f234cc5776e95d334f4004f7194a0))
* **docker:** enforce and verify optional native bindings during npm ci ([4854135](https://github.com/yukazakiri/koakademy/commit/48541356b5edb1734bb4176bd045fc6195762764))
* **enrollments:** respect scheduling conflict policy and online delivery modes in workbench ([#609](https://github.com/yukazakiri/koakademy/issues/609)) ([2b9e0fd](https://github.com/yukazakiri/koakademy/commit/2b9e0fd430487e91d81c30a6897ee12a8ccfbeba))
* **faculty:** display actual class capacity, wire roster actions, and add roster search ([#591](https://github.com/yukazakiri/koakademy/issues/591)) ([ff58d34](https://github.com/yukazakiri/koakademy/commit/ff58d3459369a5a7bde299403c3b2ca8a5f0751b))
* **faculty:** repair broken legacy /classes, /schedule, /announcements, and /settings links ([#588](https://github.com/yukazakiri/koakademy/issues/588)) ([58764ba](https://github.com/yukazakiri/koakademy/commit/58764ba363f5e77c31113ced5309f2151a91538e))
* **finance:** auto-load accounting report tabs, surface fetch errors, and harden CSV exports ([#596](https://github.com/yukazakiri/koakademy/issues/596)) ([9ebe392](https://github.com/yukazakiri/koakademy/commit/9ebe392ea541e02235dfbcf10a365897b942e491))
* **help:** stop copying ticket text into URLs and exposing staff details on ticket pages ([#593](https://github.com/yukazakiri/koakademy/issues/593)) ([2206cb6](https://github.com/yukazakiri/koakademy/commit/2206cb6af6952578f7840a2f0598c8ac41e60b61))
* **id-card:** detect faculty roles correctly and surface QR refresh failures ([#594](https://github.com/yukazakiri/koakademy/issues/594)) ([340ecaa](https://github.com/yukazakiri/koakademy/commit/340ecaab8dc2c05072b126e1556f078e3b4e5eb0))
* **mcp:** prevent OAuth 500s and harden AI integrations ([#599](https://github.com/yukazakiri/koakademy/issues/599)) ([3c220c5](https://github.com/yukazakiri/koakademy/commit/3c220c554e637168f87dda2079b1d10ec6d90f30))
* **navigation:** fix broken command palette and sidebar notification/portal routes ([#589](https://github.com/yukazakiri/koakademy/issues/589)) ([0eff3c4](https://github.com/yukazakiri/koakademy/commit/0eff3c48a8820144acb3a71ef43aef880e35dbbd))
* **octane:** disconnect file-backed SQLite connections between operations ([60a2dcb](https://github.com/yukazakiri/koakademy/commit/60a2dcb86f6720ff2b9924b2fd403a3516435d0d))
* **organizations:** send CSRF token and surface errors when switching or creating organizations ([#597](https://github.com/yukazakiri/koakademy/issues/597)) ([a587f72](https://github.com/yukazakiri/koakademy/commit/a587f721bd387c37747e53552da532f421f1b522))
* **profile:** replace plaintext password prompt, native confirm dialogs, and broken password route ([#590](https://github.com/yukazakiri/koakademy/issues/590)) ([3fc973c](https://github.com/yukazakiri/koakademy/commit/3fc973c07adc98ab492be65d1e0d73794fda996e))
* **security:** remediate all 17 Laravel security audit findings ([#551](https://github.com/yukazakiri/koakademy/issues/551)–[#567](https://github.com/yukazakiri/koakademy/issues/567)) ([#568](https://github.com/yukazakiri/koakademy/issues/568)) ([8b04865](https://github.com/yukazakiri/koakademy/commit/8b048654b92bd65078b31600aac600251792114f))
* **security:** remediate follow-up security and performance audit findings ([#570](https://github.com/yukazakiri/koakademy/issues/570)–[#582](https://github.com/yukazakiri/koakademy/issues/582)) ([#583](https://github.com/yukazakiri/koakademy/issues/583)) ([66b707b](https://github.com/yukazakiri/koakademy/commit/66b707bcc4df8b7e40d3353c84b71bd005c0334e))
* **seeders:** seed complete 4-year curricula, checklists, grades, and schedules ([#584](https://github.com/yukazakiri/koakademy/issues/584)) ([06c00e3](https://github.com/yukazakiri/koakademy/commit/06c00e32ada2c93c9bdae9ae774f41598efedd20))
* **self-hosting:** remediate Phase 1 production deployment, installer, and guide breakages ([#585](https://github.com/yukazakiri/koakademy/issues/585)) ([763835d](https://github.com/yukazakiri/koakademy/commit/763835d9cb36fcdb18d29ea14f99756169c674ac))
* **system-management:** wire admin monitoring sidebar link and gate Trail dashboard button ([#598](https://github.com/yukazakiri/koakademy/issues/598)) ([8365e8d](https://github.com/yukazakiri/koakademy/commit/8365e8d1acc6487db0b398597fcf23672f9694c9))


### Build System

* **deps:** bump the composer-patch group with 2 updates ([#587](https://github.com/yukazakiri/koakademy/issues/587)) ([aeb518e](https://github.com/yukazakiri/koakademy/commit/aeb518e4d11e41997b92a6e917f86420f24ced8f))


### Documentation

* **readme:** refresh overview screenshots with SaaS showcase visuals ([909c3e7](https://github.com/yukazakiri/koakademy/commit/909c3e71cd35a30b437478e8211504ebedf729b6))
* **site:** add showcase screenshots across docs and user guides ([782b54e](https://github.com/yukazakiri/koakademy/commit/782b54eeff17417a1143bf6db0d519824c62ec1f))


### Tests

* improve administrator class management workflows ([#615](https://github.com/yukazakiri/koakademy/issues/615)) ([8a0e789](https://github.com/yukazakiri/koakademy/commit/8a0e789f313ceabcb1e2acaad423e375dd1a59c0))


### Maintenance

* **library:** bump koakademy/library-system to v1.3.0 and add eBook screening tests ([9b1a84a](https://github.com/yukazakiri/koakademy/commit/9b1a84a4cb3f775429b7881317f9125210ee03f9))
* **library:** bump koakademy/library-system to v1.4.0 with academic PDF extraction and Laravel AI decisioning ([6ec0467](https://github.com/yukazakiri/koakademy/commit/6ec046720278b786cd6338adf852181b3026a7df))
* **library:** bump koakademy/library-system to v1.5.0 with per-eBook visibility controls ([4f0079f](https://github.com/yukazakiri/koakademy/commit/4f0079ff738de4e08cb6e9276fbb07d6a64d9230))

## [1.31.0](https://github.com/yukazakiri/koakademy/compare/v1.30.1...v1.31.0) (2026-11-21)


### Features

* **classes:** add visual weekly schedule editor ([#546](https://github.com/yukazakiri/koakademy/issues/546)) ([f336cb2](https://github.com/yukazakiri/koakademy/commit/f336cb2271edfd72281619bce1b1fab4d6eade71))
* **grades:** add grade-release workflow and clearance management ([#537](https://github.com/yukazakiri/koakademy/issues/537)) ([a3679a9](https://github.com/yukazakiri/koakademy/commit/a3679a91b6435f3779a91d8f18025b83dda340b4))


### Bug Fixes

* **classes:** preserve schedule draft revisions ([#545](https://github.com/yukazakiri/koakademy/issues/545)) ([9968fc2](https://github.com/yukazakiri/koakademy/commit/9968fc22d2e707fd3104c998fb7ab222ae9926dc))
* **classes:** streamline schedule management ([#543](https://github.com/yukazakiri/koakademy/issues/543)) ([ddb1a44](https://github.com/yukazakiri/koakademy/commit/ddb1a44cf825250b5a5d660d1b2fc23e34443ebe))
* clearance gating for posted final grades ([#542](https://github.com/yukazakiri/koakademy/issues/542)) ([9add728](https://github.com/yukazakiri/koakademy/commit/9add7288779d1e46177d95c0c51835dd77798586))
* **deps:** patch coolsam/modules for Filament 5 widget command ([4332299](https://github.com/yukazakiri/koakademy/commit/43322995fb535c90b02308546ab43a9820a8b59c))
* **docker:** harden koakademy startup healthcheck and workers ([#547](https://github.com/yukazakiri/koakademy/issues/547)) ([4abf1a9](https://github.com/yukazakiri/koakademy/commit/4abf1a93ef7c59e34eb2b4cd118eafe63c626dd6))
* **docker:** include Composer patches in vendor builds ([#544](https://github.com/yukazakiri/koakademy/issues/544)) ([9dffe68](https://github.com/yukazakiri/koakademy/commit/9dffe687670210081e65e3da55ff7336a618c629))
* **mcp:** support OAuth consent and client registration ([#541](https://github.com/yukazakiri/koakademy/issues/541)) ([b612468](https://github.com/yukazakiri/koakademy/commit/b6124686b993304c4c20aaf08d7a1dac37aced3b))


### Performance Improvements

* **ci:** speed up Pest tests, shard CI jobs, and parallelize container builds ([#550](https://github.com/yukazakiri/koakademy/issues/550)) ([f905065](https://github.com/yukazakiri/koakademy/commit/f9050653705668ee58d09901d1f941b827117802))
* **docker:** tune OPcache limits, nginx compression, and startup env normalization ([1687e26](https://github.com/yukazakiri/koakademy/commit/1687e269ad8406aa03930c46a2646eabbd67be80))
* **runtime:** reduce request boot overhead and disable default Laraowl ingest ([2c2a4c8](https://github.com/yukazakiri/koakademy/commit/2c2a4c82d9a321c76a260a8b2c83df47bc973144))


### Build System

* **deps:** bump the composer-minor group with 18 updates ([#539](https://github.com/yukazakiri/koakademy/issues/539)) ([c51605e](https://github.com/yukazakiri/koakademy/commit/c51605e8b9298c42cf84c08537482192f6fd49d3))
* **deps:** bump the composer-patch group with 9 updates ([#538](https://github.com/yukazakiri/koakademy/issues/538)) ([2bb02b9](https://github.com/yukazakiri/koakademy/commit/2bb02b9493de9794f7e582d04d71f286e58bc3f5))


### Tests

* **setup:** move setup catalog provider fixtures into PSR-4 files ([56ee10a](https://github.com/yukazakiri/koakademy/commit/56ee10a7b6cc084c6d4cf42824fc8243d29d0e65))

## [1.30.1](https://github.com/yukazakiri/koakademy/compare/v1.30.0...v1.30.1) (2026-11-14)


### Bug Fixes

* **ai:** block SSRF via configured provider URLs ([#527](https://github.com/yukazakiri/koakademy/issues/527)) ([8ce7dd8](https://github.com/yukazakiri/koakademy/commit/8ce7dd8b0b85301ef0ba8852300df895cdaf9fec))
* **api:** enforce tenant scope on bearer-token requests (SEC-005) ([#532](https://github.com/yukazakiri/koakademy/issues/532)) ([582112e](https://github.com/yukazakiri/koakademy/commit/582112e422aa27a69714b93b6fdcf98ce261ad67))
* **database:** enforce foreign keys on students, medical records, and profile tables (DB-006) ([#519](https://github.com/yukazakiri/koakademy/issues/519)) ([eb86067](https://github.com/yukazakiri/koakademy/commit/eb86067db76c2cfb5f933a4a607425959350921c))
* **database:** scope course and subject codes to school and harden multi-tenant student lookup (DB-007) ([#524](https://github.com/yukazakiri/koakademy/issues/524)) ([97eb46b](https://github.com/yukazakiri/koakademy/commit/97eb46bd633580b91c5ca335d4179c9e175ebcaf))
* **database:** scope curriculum codes per school and per program ([#534](https://github.com/yukazakiri/koakademy/issues/534)) ([ab31295](https://github.com/yukazakiri/koakademy/commit/ab31295664ba53152695f56ecf9662f3c02f2d80))
* **security:** authorize grade endpoints and restrict enrollment writes (SEC-002) ([#523](https://github.com/yukazakiri/koakademy/issues/523)) ([78d5120](https://github.com/yukazakiri/koakademy/commit/78d5120ab1ddaa43a008c83dbfd216c90ca31554))
* **security:** enforce canAccess() authorization on Cashier and GeneralSettings pages (SEC-010) ([#531](https://github.com/yukazakiri/koakademy/issues/531)) ([a1f9689](https://github.com/yukazakiri/koakademy/commit/a1f9689d53aabe66fd3fab5d3b287e7423a13780))
* **security:** enforce Sanctum token expiration, mobile abilities, and restrict signup lookup (SEC-014) ([#526](https://github.com/yukazakiri/koakademy/issues/526)) ([165fc17](https://github.com/yukazakiri/koakademy/commit/165fc17dae0e1acb3de5274328e02b2eff2e901c))
* **security:** escape student data in print schedule dialog and null opener (SEC-012) ([#529](https://github.com/yukazakiri/koakademy/issues/529)) ([c3428d7](https://github.com/yukazakiri/koakademy/commit/c3428d7eb5b3b72a7b36bb4905ceb0869418283c))
* **security:** guard assessment and export download routes and move to private disk (SEC-006) ([#533](https://github.com/yukazakiri/koakademy/issues/533)) ([177445b](https://github.com/yukazakiri/koakademy/commit/177445bece6ef68255e12f2bd3823ede5eeafad0))
* **security:** harden .env writer against newline injection and backreference expansion (SEC-016) ([#518](https://github.com/yukazakiri/koakademy/issues/518)) ([826668f](https://github.com/yukazakiri/koakademy/commit/826668f0e929975bc898e6986c31bf163ffed5a2))
* **security:** prevent cross-student and cross-faculty API data exposure (SEC-013) ([#528](https://github.com/yukazakiri/koakademy/issues/528)) ([488465e](https://github.com/yukazakiri/koakademy/commit/488465ea1b4bccb68a5e2366633584809fa2be93))
* **security:** prevent privilege escalation and restrict role assignment (SEC-007) ([#520](https://github.com/yukazakiri/koakademy/issues/520)) ([0e0e92a](https://github.com/yukazakiri/koakademy/commit/0e0e92a116a5453356ee4778f63e2a295f56d4d3))
* **security:** rate limit auth endpoints and enforce lockout (SEC-009) ([#536](https://github.com/yukazakiri/koakademy/issues/536)) ([eaba212](https://github.com/yukazakiri/koakademy/commit/eaba212a21d521a4dc27cd6aff9441e20d1e2106))
* **security:** restore mass-assignment protection and model allowlists (SEC-004) ([#535](https://github.com/yukazakiri/koakademy/issues/535)) ([fc6a03e](https://github.com/yukazakiri/koakademy/commit/fc6a03e965eaf168753bc3fc217247e300db0a74))
* **security:** restrict upload MIME types and secure file storage (SEC-011) ([#530](https://github.com/yukazakiri/koakademy/issues/530)) ([3ddd608](https://github.com/yukazakiri/koakademy/commit/3ddd608288dbf00b42d8d5e5d0412918f39f96e2))


### Build System

* **deps:** bump the composer-minor group with 7 updates ([#522](https://github.com/yukazakiri/koakademy/issues/522)) ([21ac1e2](https://github.com/yukazakiri/koakademy/commit/21ac1e2a1513364597d1dca09413ce2293098eaa))
* **deps:** bump the composer-patch group with 6 updates ([#521](https://github.com/yukazakiri/koakademy/issues/521)) ([1d01ebd](https://github.com/yukazakiri/koakademy/commit/1d01ebd4e600b39cb2bfa6ab12b6ea158dceb9ea))

## [1.30.0](https://github.com/yukazakiri/koakademy/compare/v1.29.0...v1.30.0) (2026-11-05)


### Features

* **ai:** gate AI and MCP surfaces with managed flags ([#472](https://github.com/yukazakiri/koakademy/issues/472)) ([ce8502b](https://github.com/yukazakiri/koakademy/commit/ce8502b93753cbfed47fa6ba783f0ca806c0d64d))
* **ai:** revamp administrator AI floating widget with ReUI components ([#481](https://github.com/yukazakiri/koakademy/issues/481)) ([b01f196](https://github.com/yukazakiri/koakademy/commit/b01f1965001ddc97d979e227ec8cb85205dac0dc))
* **classes:** revamp class creation wizard with live visualizer ([#479](https://github.com/yukazakiri/koakademy/issues/479)) ([948c041](https://github.com/yukazakiri/koakademy/commit/948c0413b844a844d20867593fa0e753c3891506))
* **classes:** revamp edit modal and index page with visualizer & KPI strip ([#480](https://github.com/yukazakiri/koakademy/issues/480)) ([43cee25](https://github.com/yukazakiri/koakademy/commit/43cee256d4f766a10e97cfc4df885dd6c721ec9e))
* **extensions:** add enterprise licensing and contributor SDK ([#486](https://github.com/yukazakiri/koakademy/issues/486)) ([ff3cae9](https://github.com/yukazakiri/koakademy/commit/ff3cae913b14b11737380446472f2119e3e60b28))
* **finance:** separate tuition transaction adjustment from resolution for multi-transaction workflows ([#516](https://github.com/yukazakiri/koakademy/issues/516)) ([8cde3ec](https://github.com/yukazakiri/koakademy/commit/8cde3ecf46919aab7aedfbfd60c816d88606a963))
* **finance:** support payment adjustment and multi-receipt photo uploads for tuition update requests ([#515](https://github.com/yukazakiri/koakademy/issues/515)) ([037eb56](https://github.com/yukazakiri/koakademy/commit/037eb56f85320ae834fa344dd0f6f8e1c9cc742f))
* **modules:** prefer Packagist for public packages ([#488](https://github.com/yukazakiri/koakademy/issues/488)) ([2191d57](https://github.com/yukazakiri/koakademy/commit/2191d57e7200e749f7f25f400408d8863722cc11))
* **scheduling:** revamp class workspace and delivery modes ([#477](https://github.com/yukazakiri/koakademy/issues/477)) ([4f89838](https://github.com/yukazakiri/koakademy/commit/4f89838bc5df60d172992868cefeab61e9342c14))
* **scheduling:** unify conflict engine, cohort offering generator, and schedule planner UX ([#473](https://github.com/yukazakiri/koakademy/issues/473)) ([5f7db97](https://github.com/yukazakiri/koakademy/commit/5f7db975da2855d3188004c01d0c6f7418d74ccc))
* **students:** configure student policies and identifiers ([#499](https://github.com/yukazakiri/koakademy/issues/499)) ([2cb02e4](https://github.com/yukazakiri/koakademy/commit/2cb02e450eec1737be8f450c8499fe800dbe94cb))
* **students:** revamp student configuration UI with ReUI and Apple-style hierarchy ([#506](https://github.com/yukazakiri/koakademy/issues/506)) ([c9a4de6](https://github.com/yukazakiri/koakademy/commit/c9a4de6e153492655de98b989d5a177ff89ab7ba))
* **students:** simplify configuration and add custom fields ([6e74308](https://github.com/yukazakiri/koakademy/commit/6e743088ba7e029565c76a84ecf00739895f768f))
* **themes:** adopt Shadebridge and system color defaults ([b884bd5](https://github.com/yukazakiri/koakademy/commit/b884bd5f5082f887b432e0c27358fb460adca1f7))
* **themes:** adopt Shadebridge and system color defaults ([#466](https://github.com/yukazakiri/koakademy/issues/466)) ([2ff2603](https://github.com/yukazakiri/koakademy/commit/2ff2603497dcd9a46bd30c1efcaa34776ee5acf3))


### Bug Fixes

* **ai:** prevent replay duplicates and harden AI widget reliability ([#474](https://github.com/yukazakiri/koakademy/issues/474)) ([c556f15](https://github.com/yukazakiri/koakademy/commit/c556f15a05123e80f11684bde0bd3437aff85dc6))
* **database:** dynamically resolve school_id in student statuses migration ([#420](https://github.com/yukazakiri/koakademy/issues/420)) ([#496](https://github.com/yukazakiri/koakademy/issues/496)) ([75f5164](https://github.com/yukazakiri/koakademy/commit/75f51641dd1f592c4085f44858e28478b9487d6d))
* **database:** migration hygiene, money precision, grade constraints, and JSON indexing ([#424](https://github.com/yukazakiri/koakademy/issues/424)) ([#492](https://github.com/yukazakiri/koakademy/issues/492)) ([06a34ca](https://github.com/yukazakiri/koakademy/commit/06a34ca6bd50a81826bcc6638b68f931dd056700))
* **database:** normalize student_id across tables and make repairs cross-driver ([#417](https://github.com/yukazakiri/koakademy/issues/417)) ([#485](https://github.com/yukazakiri/koakademy/issues/485)) ([d4f21a0](https://github.com/yukazakiri/koakademy/commit/d4f21a0d103e7fe8028b68e6fd9e9d5e985c7174))
* **database:** preserve defaults during PostgreSQL jsonb migration ([0e18b3b](https://github.com/yukazakiri/koakademy/commit/0e18b3bb46e01f3cd5d2e093f8d2a2568fae92c1))
* **database:** preserve legacy financial orphans on PostgreSQL ([482faed](https://github.com/yukazakiri/koakademy/commit/482faedc457d5cfbca20a1b04c2184934e8466c2))
* **database:** restrict cascading deletes on financial ledgers and signed documents ([#418](https://github.com/yukazakiri/koakademy/issues/418)) ([#484](https://github.com/yukazakiri/koakademy/issues/484)) ([f2da72f](https://github.com/yukazakiri/koakademy/commit/f2da72fce7f20c4f71151ee12292aea20e72afa4))
* **database:** tolerate legacy financial foreign keys ([5391f2d](https://github.com/yukazakiri/koakademy/commit/5391f2dad5844fa4082494d22c83c08456b694c4))
* **db:** restore missing model tables and drop dead models ([#419](https://github.com/yukazakiri/koakademy/issues/419)) ([#483](https://github.com/yukazakiri/koakademy/issues/483)) ([31e9def](https://github.com/yukazakiri/koakademy/commit/31e9defce7f2542d962ab810f2fbcb8ecb6663aa))
* **docs:** stop tracking stale Astro content cache ([c45ed32](https://github.com/yukazakiri/koakademy/commit/c45ed321268867a144a58fc97ac70003e1b5503c))
* **filament:** flush Pennant feature-flag cache on panel routes ([#511](https://github.com/yukazakiri/koakademy/issues/511)) ([e111593](https://github.com/yukazakiri/koakademy/commit/e111593c7e4efd7f48e5577a13fc02d3d24b29ff))
* **finance:** preserve enrollment down payments ([#508](https://github.com/yukazakiri/koakademy/issues/508)) ([a59de81](https://github.com/yukazakiri/koakademy/commit/a59de81abfc210fa0f0429b3c60ac87252bdde49))
* **modules:** recheck state table after a negative availability check ([#469](https://github.com/yukazakiri/koakademy/issues/469)) ([29ef13d](https://github.com/yukazakiri/koakademy/commit/29ef13d66cf5e555a6f107bd21aa1b639da73215))
* **octane:** reset request-scoped state between requests ([#468](https://github.com/yukazakiri/koakademy/issues/468)) ([bec7253](https://github.com/yukazakiri/koakademy/commit/bec7253f7e40ba718a37bd586b191d4055a6f8e5))
* **queue:** add supervisors for transfers and assessment exports, route PDF jobs to redis-pdf ([#471](https://github.com/yukazakiri/koakademy/issues/471)) ([88d2b96](https://github.com/yukazakiri/koakademy/commit/88d2b9610b3affe894c9a7761a5f17e3309ea7b7))
* **queue:** keep retry_after above export job timeouts ([#490](https://github.com/yukazakiri/koakademy/issues/490)) ([eb42e2e](https://github.com/yukazakiri/koakademy/commit/eb42e2e577bd12a45703d63cbe7638db3eddf365))
* **scheduling:** support mixed delivery per class meeting ([#478](https://github.com/yukazakiri/koakademy/issues/478)) ([6db7d77](https://github.com/yukazakiri/koakademy/commit/6db7d77765598f9452449f4936666f4e8cf69d1c))
* **search:** make search SQL portable across database drivers ([#465](https://github.com/yukazakiri/koakademy/issues/465)) ([4780a14](https://github.com/yukazakiri/koakademy/commit/4780a148ec8aaafe0bc882c52b02979314a67149))
* **security:** guard sensitive columns against API mass assignment ([#493](https://github.com/yukazakiri/koakademy/issues/493)) ([f158d26](https://github.com/yukazakiri/koakademy/commit/f158d269ea4652f940180627b3c9fa551685dc08))
* **security:** harden SVG uploads, enforce API flag, and secure session defaults ([#415](https://github.com/yukazakiri/koakademy/issues/415)) ([#495](https://github.com/yukazakiri/koakademy/issues/495)) ([62f51fb](https://github.com/yukazakiri/koakademy/commit/62f51fbee4e2a23eb4b03a23acd6637858b01de6))
* **security:** prevent stored XSS and redact secrets in settings API ([#401](https://github.com/yukazakiri/koakademy/issues/401)) ([#494](https://github.com/yukazakiri/koakademy/issues/494)) ([e1a70a9](https://github.com/yukazakiri/koakademy/commit/e1a70a982b1609af901f2adb887ca41b7239a9f0))
* **student:** show tuition update request on mobile ([b551ade](https://github.com/yukazakiri/koakademy/commit/b551ade9e0e230e43693e78ee26d28dcd303fcbc))
* **students:** prevent tuition formatting type errors ([d22081f](https://github.com/yukazakiri/koakademy/commit/d22081fa726a2d5a236baae3b60ea5db2a099e5b))
* **tenancy:** prefix faculty cache keys with tenant school ID ([#482](https://github.com/yukazakiri/koakademy/issues/482)) ([18c94cf](https://github.com/yukazakiri/koakademy/commit/18c94cfcc614d4a63144db771aaedf992bfa4482))
* **timetable:** scope conflict cache clearing to conflict keys ([#517](https://github.com/yukazakiri/koakademy/issues/517)) ([16424ad](https://github.com/yukazakiri/koakademy/commit/16424ad8cd50ff136d85dcd1e503de8269a831f1))
* update Cashier to v1.1.1 for atomic payments ([#491](https://github.com/yukazakiri/koakademy/issues/491)) ([0e58152](https://github.com/yukazakiri/koakademy/commit/0e581524ffdca1b4510c06434423cdc9ef8a40e4))
* **users:** resolve department attribute and relation name collision ([#513](https://github.com/yukazakiri/koakademy/issues/513)) ([#514](https://github.com/yukazakiri/koakademy/issues/514)) ([5254496](https://github.com/yukazakiri/koakademy/commit/525449629722307f3905292d2aeb12da730c9206))


### Performance Improvements

* **api:** cap per_page on API and admin endpoints ([#462](https://github.com/yukazakiri/koakademy/issues/462)) ([79bc6a5](https://github.com/yukazakiri/koakademy/commit/79bc6a5dce06e4dde8c8b1d446f33232cfbf979c))
* **database:** add missing indexes on hot enrollment, schedule and finance tables ([#509](https://github.com/yukazakiri/koakademy/issues/509)) ([ced7910](https://github.com/yukazakiri/koakademy/commit/ced79109c8dbd2b6d8d0ccbb720b99f138f6cc27))
* **db:** drop redundant and low-cardinality indexes ([#467](https://github.com/yukazakiri/koakademy/issues/467)) ([a433ea6](https://github.com/yukazakiri/koakademy/commit/a433ea650b10b95af700f524d36be7151287a560))
* **queue:** adopt queue-prefork for horizon and worker memory savings ([#512](https://github.com/yukazakiri/koakademy/issues/512)) ([50ffc0e](https://github.com/yukazakiri/koakademy/commit/50ffc0e88ca37ea4820397723720b6310ef66104))


### Build System

* **deps:** bump astrophp/trail from 0.3.2 to 1.0.0 in the composer-major group ([#502](https://github.com/yukazakiri/koakademy/issues/502)) ([f5ffc04](https://github.com/yukazakiri/koakademy/commit/f5ffc04e4d9528049157a04d8cba7ef4e85e502f))
* **deps:** bump the composer-minor group across 1 directory with 15 updates ([#507](https://github.com/yukazakiri/koakademy/issues/507)) ([bc459c8](https://github.com/yukazakiri/koakademy/commit/bc459c81b8430756403bfc0efe3a111b78fe2410))
* **deps:** bump the composer-patch group across 1 directory with 12 updates ([#500](https://github.com/yukazakiri/koakademy/issues/500)) ([f9d9c20](https://github.com/yukazakiri/koakademy/commit/f9d9c20552ca929122ecf93f9bef07af8fb65904))
* **deps:** bump the docker-base-images group in /docker with 2 updates ([#498](https://github.com/yukazakiri/koakademy/issues/498)) ([4857af4](https://github.com/yukazakiri/koakademy/commit/4857af45b078d4212c30509875777a8c0456e553))
* **deps:** bump the github-actions group with 3 updates ([#497](https://github.com/yukazakiri/koakademy/issues/497)) ([2d36871](https://github.com/yukazakiri/koakademy/commit/2d3687112b592588dbba8dd12c0b9aca9e93554b))


### Documentation

* make KoAkademy README welcoming, scannable, and transparent ([#476](https://github.com/yukazakiri/koakademy/issues/476)) ([a0dd134](https://github.com/yukazakiri/koakademy/commit/a0dd134b2708dfd7349068b1af66afc8ae4a5ab5))
* **themes:** add light and dark previews and fix overview slug ([6c841e0](https://github.com/yukazakiri/koakademy/commit/6c841e0f0317448ea863c8dbb033b174d6863aeb))


### Code Refactoring

* **modules:** install features from their dedicated repositories ([#487](https://github.com/yukazakiri/koakademy/issues/487)) ([93a638b](https://github.com/yukazakiri/koakademy/commit/93a638b3aef7bc6e1266d91384ab544f7a672caa))


### Tests

* **cashier:** cover mixed settlement balance allocation ([#510](https://github.com/yukazakiri/koakademy/issues/510)) ([55a43e1](https://github.com/yukazakiri/koakademy/commit/55a43e1efa135d33d5c5792761ed04dbf6129e1a))
* revamp curriculum workspace and add global subject search ([#470](https://github.com/yukazakiri/koakademy/issues/470)) ([a163826](https://github.com/yukazakiri/koakademy/commit/a1638262c4b017a6d19b96e40ef532884690deee))


### Maintenance

* **modules:** lock released 1.1 packages ([#489](https://github.com/yukazakiri/koakademy/issues/489)) ([62ba77f](https://github.com/yukazakiri/koakademy/commit/62ba77fe1c59f3b88876f7011337bc737f0db712))

## [1.29.0](https://github.com/yukazakiri/koakademy/compare/v1.28.0...v1.29.0) (2026-10-22)


### Features

* **admissions:** rebuild the applicants inbox with application cancellation ([#452](https://github.com/yukazakiri/koakademy/issues/452)) ([171b692](https://github.com/yukazakiri/koakademy/commit/171b692e62deadf54419300b4200d3a4ebf2d829))
* **ai:** integrate Astro Trail observability for Laravel AI agents ([5d0e377](https://github.com/yukazakiri/koakademy/commit/5d0e37732c25564625dde0e52453fd5bc984f21f))
* **enrollment:** extend delivery cancellation and curriculum selection ([#393](https://github.com/yukazakiri/koakademy/issues/393)) ([d06c6a7](https://github.com/yukazakiri/koakademy/commit/d06c6a752334a2cb78943a3358fec735142fcea6))
* **enrollment:** support pinned lecture and laboratory discount scope ([#395](https://github.com/yukazakiri/koakademy/issues/395)) ([b332a81](https://github.com/yukazakiri/koakademy/commit/b332a81c3668517883bbb43f0cd528e4f441cb94))
* **enrollment:** truthful workflow builder, runtime fixes, and enrollment cancellation ([#390](https://github.com/yukazakiri/koakademy/issues/390)) ([99a4995](https://github.com/yukazakiri/koakademy/commit/99a49957d200b60339b1b3a6ee47e6149ee4db0c))
* **features:** redesign feature access and add Beta Access distribution ([#454](https://github.com/yukazakiri/koakademy/issues/454)) ([11ed276](https://github.com/yukazakiri/koakademy/commit/11ed27617638b34304b26cb787b453e426e8cfb5))
* **filament:** install and configure undo toast plugin ([#386](https://github.com/yukazakiri/koakademy/issues/386)) ([32e294b](https://github.com/yukazakiri/koakademy/commit/32e294bbcfda9ceb66ea8502c7dd5969881cd345))
* **profile:** revamp profile UI with ReUI and add universal calendar sync (Phase 1) ([#389](https://github.com/yukazakiri/koakademy/issues/389)) ([6df5ba3](https://github.com/yukazakiri/koakademy/commit/6df5ba35bab359f4b663a24430f404b76994b2d5))
* **search:** add curriculum edit links and schedule search ([#450](https://github.com/yukazakiri/koakademy/issues/450)) ([ca27622](https://github.com/yukazakiri/koakademy/commit/ca2762266c0d3eab0efdc93e940160e6eac410f5))
* **users:** add administrator security and access management ([2e5ea27](https://github.com/yukazakiri/koakademy/commit/2e5ea2708ae01c7c60fb0ac64857641a6e5325d8))
* **users:** add administrator security and access management ([#396](https://github.com/yukazakiri/koakademy/issues/396)) ([530a97c](https://github.com/yukazakiri/koakademy/commit/530a97c8962977a9cb1e20bfa1853a17dd4e5d80))
* **users:** rebuild user management on the ReUI data grid ([#443](https://github.com/yukazakiri/koakademy/issues/443)) ([60a8d10](https://github.com/yukazakiri/koakademy/commit/60a8d10a8322e4516e8808e9b3bac1d23fde16b9))
* **users:** revamp administrator account directory ([c4de260](https://github.com/yukazakiri/koakademy/commit/c4de260ee08f5dea0d69fac4cb2bcc8f569fa3f7))


### Bug Fixes

* **admissions:** register the applicant routes in the Ziggy manifest ([#453](https://github.com/yukazakiri/koakademy/issues/453)) ([b04c7a9](https://github.com/yukazakiri/koakademy/commit/b04c7a9d12724cde0d2c15a9ad2b50574ee1a668))
* **auth:** derive faculty signup role from the institutional record ([#442](https://github.com/yukazakiri/koakademy/issues/442)) ([68d2843](https://github.com/yukazakiri/koakademy/commit/68d284378f984857bbd37cdf9fc0c2d6b481b799))
* **classes:** move the class list to server-side filtering, sorting and pagination ([#451](https://github.com/yukazakiri/koakademy/issues/451)) ([478e4cc](https://github.com/yukazakiri/koakademy/commit/478e4ccf1a5bc8f9af87f8b0a6aebd9bf90f9bff))
* **docker:** bump FrankenPHP base image to 1.13.1 for laravel/octane 2.21 ([#394](https://github.com/yukazakiri/koakademy/issues/394)) ([07ad17c](https://github.com/yukazakiri/koakademy/commit/07ad17ca54d78aa17dc9934b7e1081bae760d7b4))
* **enrollments:** repair the grade verification endpoint ([#445](https://github.com/yukazakiri/koakademy/issues/445)) ([af7b350](https://github.com/yukazakiri/koakademy/commit/af7b350ee0b8e30fa37986b78a78932421faef90))
* **enrollment:** unify assessed fees and configurable pricing rules ([#391](https://github.com/yukazakiri/koakademy/issues/391)) ([6565863](https://github.com/yukazakiri/koakademy/commit/6565863605ff47e73e714ff80bec25cd3939a09d))
* **global-search:** match what users type and make every portal agree ([#397](https://github.com/yukazakiri/koakademy/issues/397)) ([2cfe153](https://github.com/yukazakiri/koakademy/commit/2cfe15355117b579afe8ddad221f3f059c0afe6b))
* **grading:** normalize checklist subject status wording ([2a977f9](https://github.com/yukazakiri/koakademy/commit/2a977f96c7edd0df13ab7f8575af775da28ce9ac))
* **mail:** publish missing mail recipient lookup migration ([#444](https://github.com/yukazakiri/koakademy/issues/444)) ([08cc8e8](https://github.com/yukazakiri/koakademy/commit/08cc8e8d4ae42dbc9951ceffaae5d42b0a443e96))
* **search:** expose global search routes in Ziggy manifest ([#441](https://github.com/yukazakiri/koakademy/issues/441)) ([19be243](https://github.com/yukazakiri/koakademy/commit/19be243e55c8a76667463ebd93e07bf8a92540a6))
* **search:** restore Scout index names and narrow class search in the engine ([#459](https://github.com/yukazakiri/koakademy/issues/459)) ([12e2974](https://github.com/yukazakiri/koakademy/commit/12e2974cffe3da79a3a647255e0c10c283960cd0))
* **security:** patch PHP and Node runtimes for October 2026 CVEs ([#457](https://github.com/yukazakiri/koakademy/issues/457)) ([e95c506](https://github.com/yukazakiri/koakademy/commit/e95c506c27b22e76f5853388c7ed166db2a123d0))
* **settings:** make settings delete recoverable and lock the API down ([#448](https://github.com/yukazakiri/koakademy/issues/448)) ([06be0d1](https://github.com/yukazakiri/koakademy/commit/06be0d1535824999a1d4cbf865f513f31e4280ad))
* **users:** allow safe administrator self-edit ([#446](https://github.com/yukazakiri/koakademy/issues/446)) ([6d0fe88](https://github.com/yukazakiri/koakademy/commit/6d0fe888ac0188f710721af84b65b5c6f3ba52d9))
* **users:** expose user management routes in Ziggy manifest ([#447](https://github.com/yukazakiri/koakademy/issues/447)) ([6508482](https://github.com/yukazakiri/koakademy/commit/65084821c645dc68f0607d5ebb75cc53c3893384))
* **users:** restore detail viewing for existing directory viewers ([604e1a6](https://github.com/yukazakiri/koakademy/commit/604e1a61c5cea62f7d8fcda09e9f0ed6fba500fd))
* **users:** tolerate existing user management schema on upgrade ([7a34b72](https://github.com/yukazakiri/koakademy/commit/7a34b7247074a3861ceed8d2c9af0b4407d7050c))
* **users:** unify system role resolution through Spatie ([#398](https://github.com/yukazakiri/koakademy/issues/398)) ([4e3dd68](https://github.com/yukazakiri/koakademy/commit/4e3dd680cd2d4b065368ae54555735317ecb5545))


### Performance Improvements

* **docker:** cut runtime image size by shipping only what the app needs ([#460](https://github.com/yukazakiri/koakademy/issues/460)) ([056027c](https://github.com/yukazakiri/koakademy/commit/056027c0ee400c0ad9cd8ca6e7fc67ce6dfe693f))
* **grading:** centralise the grade formula and cut bulk and dashboard query counts ([#449](https://github.com/yukazakiri/koakademy/issues/449)) ([0ab5dd1](https://github.com/yukazakiri/koakademy/commit/0ab5dd1207ec93724a495423b7bafd2b7f19ba86))
* **runtime:** bound the redis timeouts, queue the scout index and sample the recorders ([#455](https://github.com/yukazakiri/koakademy/issues/455)) ([b995018](https://github.com/yukazakiri/koakademy/commit/b99501813430948a6d39fd225a0e8e7b52e68460))
* **tables:** remove N+1 relation queries from the administrator tables ([#456](https://github.com/yukazakiri/koakademy/issues/456)) ([4616d8c](https://github.com/yukazakiri/koakademy/commit/4616d8c644ce0de8a3f3eed15b89453ba0b71fa9))


### Continuous Integration

* gate delivery on validated source and production approval ([#458](https://github.com/yukazakiri/koakademy/issues/458)) ([027d2bb](https://github.com/yukazakiri/koakademy/commit/027d2bb72dd4fd1a4a7315d184fafe5efdd4cd3f))
* retry the production dependency audit on registry outages ([f12bf06](https://github.com/yukazakiri/koakademy/commit/f12bf068cca0562c6d05d261501b443390b0e2af))
* run installer checks on release публикаation ([402388a](https://github.com/yukazakiri/koakademy/commit/402388a5a2e1e13f371cdd4597bcf5cf36a1a0b2))
* satisfy shellcheck on the production dependency audit script ([ef71503](https://github.com/yukazakiri/koakademy/commit/ef7150361e1002c89ab2ff0f93256cfccd194014))


### Documentation

* **features:** document platform capabilities and organize to OSS standards ([eec2bb9](https://github.com/yukazakiri/koakademy/commit/eec2bb928fa3f874786cfc1fea82adb11daa0a40))
* organize project guides in Astro documentation ([#392](https://github.com/yukazakiri/koakademy/issues/392)) ([81770b1](https://github.com/yukazakiri/koakademy/commit/81770b116d2d44e8d06e51cb63838b3c8350e882))


### Tests

* **users:** align admin fixtures with action permissions ([44e4398](https://github.com/yukazakiri/koakademy/commit/44e4398f393390b7eb725f910b41c192dc137240))


### Maintenance

* **deps:** update composer dependencies and rebuild filament assets ([23af9f9](https://github.com/yukazakiri/koakademy/commit/23af9f9d38068ba56e969a403f0d2124a1d7fad1))

## [1.28.0](https://github.com/yukazakiri/koakademy/compare/v1.27.0...v1.28.0) (2026-10-13)


### Features

* **administrators:** revamp faculty management with Re UI design system ([#383](https://github.com/yukazakiri/koakademy/issues/383)) ([fa3dc41](https://github.com/yukazakiri/koakademy/commit/fa3dc418345e1444fa58119289d7cda510bec316))
* **ai-mcp:** add student lifecycle, cross-student transfer, and audit tools ([#378](https://github.com/yukazakiri/koakademy/issues/378)) ([d8f00c9](https://github.com/yukazakiri/koakademy/commit/d8f00c9f9072833b50e13dded0ffd444fafc49b8))
* **ai:** integrate AI chat in admin shell with persistent widget and approval gates ([#376](https://github.com/yukazakiri/koakademy/issues/376)) ([7c8c6c3](https://github.com/yukazakiri/koakademy/commit/7c8c6c34aec2db4aefd082bf6052f1d2caa5a41a))
* **enrollment:** Interactive Enrollment Pipeline Studio & Email Template Editor ([#379](https://github.com/yukazakiri/koakademy/issues/379)) ([bcec55d](https://github.com/yukazakiri/koakademy/commit/bcec55d712645ee520e5e5645afe575a2f70450e))
* **features:** revamp local feature access and distribution ([#382](https://github.com/yukazakiri/koakademy/issues/382)) ([4642d64](https://github.com/yukazakiri/koakademy/commit/4642d64f969ce059a6eda59e421705809fd6a568))
* **finance:** add email delivery and resend capability for tuition update requests ([#385](https://github.com/yukazakiri/koakademy/issues/385)) ([b6f2470](https://github.com/yukazakiri/koakademy/commit/b6f2470848a89dde0efdea06ba5c61d633e347df))
* **finance:** revamp tuition update requests UI with Re UI and resolve unrecorded payments ([#384](https://github.com/yukazakiri/koakademy/issues/384)) ([74c1267](https://github.com/yukazakiri/koakademy/commit/74c12673d8bda919520873cb9d1653f5f6b8e2f3))
* **library:** redesign library portal and admin center with ReUI and Spectrum UI ([#377](https://github.com/yukazakiri/koakademy/issues/377)) ([79abdcc](https://github.com/yukazakiri/koakademy/commit/79abdccf244f611176a9c7e63b3fa8281cabbfa1))
* **observability:** install Laralyze for production ([0e9295a](https://github.com/yukazakiri/koakademy/commit/0e9295a69ccb71964c0131086574c9e372a7178a))
* **observability:** purge or schedule cleanup of Pulse, Telescope, mail, and activity logs ([#381](https://github.com/yukazakiri/koakademy/issues/381)) ([7cb1471](https://github.com/yukazakiri/koakademy/commit/7cb14710a39974b08411b736a4b7ef9d0303b642))


### Bug Fixes

* **build:** raise Wayfinder memory limit and resolve PHP binary during asset build ([d6819d6](https://github.com/yukazakiri/koakademy/commit/d6819d6614af120b715aa88ff4b4efdffb676442))
* **db:** alter student_enrollment.course_id varchar to bigint ([7ef0c57](https://github.com/yukazakiri/koakademy/commit/7ef0c573a8b36947d20c04532632bbcc7da1c435))
* **db:** alter student_enrollment.student_id varchar to bigint ([59cff92](https://github.com/yukazakiri/koakademy/commit/59cff92363ec0ebf14b2a75627da8b6f053b4b7c))
* **enrollments:** restore CAST join for varchar course_id to fix 500 on admin enrollments index ([7d3a7a8](https://github.com/yukazakiri/koakademy/commit/7d3a7a85cf26dcea47b8edc3171f1baeeedbcadb))
* **observability:** allow Spatie super_admin/developer to view Laralyze ([54eb1e9](https://github.com/yukazakiri/koakademy/commit/54eb1e9e4526fb96aa0cd99050c1caff5faaad03))
* **routing:** support loopback hosts in local dev and streamline dev stack ([#371](https://github.com/yukazakiri/koakademy/issues/371)) ([af04b68](https://github.com/yukazakiri/koakademy/commit/af04b68f8b22dad9897213258af370ecb6867b95))
* **students:** optimize search persistence, resolver stability, and list reloads ([862e813](https://github.com/yukazakiri/koakademy/commit/862e81365b19234de2094cc556ef09f5235c0332))


### Performance Improvements

* optimize search, pagination, and data loading for admin enrollments, classes, and students ([fef100c](https://github.com/yukazakiri/koakademy/commit/fef100cb72e5b57309bb26befdf917085d4b2ffd))


### Documentation

* **observability:** document tool access and add admin sidebar group ([5e9b8ca](https://github.com/yukazakiri/koakademy/commit/5e9b8ca4612aa4a47e58ad4641f8cdd0d775d6d9))


### Tests

* remove non-behavioral tests and guard finance authorization ([#380](https://github.com/yukazakiri/koakademy/issues/380)) ([2d75aa9](https://github.com/yukazakiri/koakademy/commit/2d75aa9b17879875e6e0b6654c485ebe77c12d5f))

## [1.27.0](https://github.com/yukazakiri/koakademy/compare/v1.26.0...v1.27.0) (2026-10-07)


### Features

* **admin:** redesign administrator dashboards and role desks ([#368](https://github.com/yukazakiri/koakademy/issues/368)) ([db77f86](https://github.com/yukazakiri/koakademy/commit/db77f869062fa0f35b103f422d53b98171063b99))
* **admin:** redesign administrator sidebar using ReUI and Spectrum UI ([2cb020a](https://github.com/yukazakiri/koakademy/commit/2cb020ac9d633f0be18140af7929ff5d43824753))
* **admin:** role-scoped dashboard desks, and fix four unreachable sections ([#367](https://github.com/yukazakiri/koakademy/issues/367)) ([cacc147](https://github.com/yukazakiri/koakademy/commit/cacc1472d61eaa3709e734645d1c0f1feacbc98c))
* **ai,auth:** redesign administrator ai chat with reui and adapt auth pages to active theme ([fce96b4](https://github.com/yukazakiri/koakademy/commit/fce96b4f22236f02d0b85eddbe8ff2d3a989ac17))
* **ai:** add SHDR-14 orb to administrator chat welcome screen ([#338](https://github.com/yukazakiri/koakademy/issues/338)) ([5b5ad5f](https://github.com/yukazakiri/koakademy/commit/5b5ad5f25e1d79fe2fdcb9c8929fbbc6ce214ee1))
* **ai:** allow administrators to upload, review, and import curriculum workbooks via MCP ([#341](https://github.com/yukazakiri/koakademy/issues/341)) ([ea2830c](https://github.com/yukazakiri/koakademy/commit/ea2830ce57bd6994a9daca08653882390b454b86))
* **ai:** let the administrator copilot use gated external MCP servers ([#356](https://github.com/yukazakiri/koakademy/issues/356)) ([e4f49bb](https://github.com/yukazakiri/koakademy/commit/e4f49bbd841cca2fb7f8b11d076f12f7512333c4))
* **analytics:** support multiple concurrent analytics providers and make third-party telemetry opt-in ([#363](https://github.com/yukazakiri/koakademy/issues/363)) ([9dd2b60](https://github.com/yukazakiri/koakademy/commit/9dd2b60beffc93bf8af76a9715fdb842a2ea0e4d))
* **auth:** implement passwordless magic link login, dynamic branding, and test db isolation ([4df54a2](https://github.com/yukazakiri/koakademy/commit/4df54a295b3effeb0bc7108d3f2673ab06e0471b))
* **auth:** redesign auth pages with ReUI split layout and isolate test database ([d5da414](https://github.com/yukazakiri/koakademy/commit/d5da4147589cdc4b7b89a38818bf3d7e3669a620))
* **identifiers:** make student IDs configurable and flexible in system settings ([#369](https://github.com/yukazakiri/koakademy/issues/369)) ([ec3bab1](https://github.com/yukazakiri/koakademy/commit/ec3bab1e86313ec2c372fb4608dde470eee6e092))
* **installer:** seamless domain-optional Swarm install with live progress ([ad9ae13](https://github.com/yukazakiri/koakademy/commit/ad9ae1391b4b4c618d3e545c81f30577492e1a20))
* **mcp:** support student special equity and origin fields in ManageStudentTool ([76c7325](https://github.com/yukazakiri/koakademy/commit/76c7325595080249296a6cf83932e349438f43f5))
* **setup:** redesign as full-page guided setup and add dynamic country catalog architecture ([0d1411d](https://github.com/yukazakiri/koakademy/commit/0d1411dc05ac1a69fadb5cb5f724ef89ca6055ba))
* **setup:** redesign as minimalist onboarding with reui and spectrum ui ([0094036](https://github.com/yukazakiri/koakademy/commit/00940365ffbde7b705571b2cec02b1808735fe7c))
* **setup:** revamp setup into guided onboarding experience for administrators ([2de79dd](https://github.com/yukazakiri/koakademy/commit/2de79ddf6c2c8f1edd9ce8d97bb8a4b10a9edc59))
* **skills:** Add agent skills and optimize settings services ([499f30a](https://github.com/yukazakiri/koakademy/commit/499f30a7126c2aa68ad554637c0807e54811bd55))
* **skills:** add and update agent skills ([009ec57](https://github.com/yukazakiri/koakademy/commit/009ec57ebfd704da3f795e9fdcd70ce8d08f159c))
* **students:** allow removing and emptying profile photos, attachments, and signatures ([#370](https://github.com/yukazakiri/koakademy/issues/370)) ([1e0eea6](https://github.com/yukazakiri/koakademy/commit/1e0eea65a084248789c3bb53e9a8ed97fe19d9a9))
* **students:** cross-link student profile and related semester enrollment ([#373](https://github.com/yukazakiri/koakademy/issues/373)) ([7901c36](https://github.com/yukazakiri/koakademy/commit/7901c36eec390071b49c3a2f6b0c974f4a5eaad4))


### Bug Fixes

* **actions:** prevent untrusted recovery tag code execution in delivery workflow ([#343](https://github.com/yukazakiri/koakademy/issues/343)) ([6ed4e38](https://github.com/yukazakiri/koakademy/commit/6ed4e38fd7e5e0d4e8e60c7f97c06128abcba125))
* **actions:** require cryptographic provenance verification for GHCR image replication in delivery workflow ([#342](https://github.com/yukazakiri/koakademy/issues/342)) ([244d9d1](https://github.com/yukazakiri/koakademy/commit/244d9d10a234f60729205cbe935e7e8dc2a765de))
* **ai-chat:** global default model, tools popover, Think/Search reasoning ([#359](https://github.com/yukazakiri/koakademy/issues/359)) ([35cc988](https://github.com/yukazakiri/koakademy/commit/35cc9880cfdeec04cecc12693ac7740a88b3f52b))
* **ai-chat:** never end a turn silently after tool failures ([#360](https://github.com/yukazakiri/koakademy/issues/360)) ([f2cafa1](https://github.com/yukazakiri/koakademy/commit/f2cafa116d9442929681914253c57999502acc51))
* **ai:** let the copilot filter the student directory by program, status, and term ([#354](https://github.com/yukazakiri/koakademy/issues/354)) ([7caf9e6](https://github.com/yukazakiri/koakademy/commit/7caf9e61750895e6b5b151ed4ce24ddc0dfe8dc2))
* **ai:** resolve class schedules by compound code and section identifier ([#335](https://github.com/yukazakiri/koakademy/issues/335)) ([3d8d66e](https://github.com/yukazakiri/koakademy/commit/3d8d66e35ab1c90e6278d0a0761811009ff23760))
* **ai:** resolve faculty by employee number, read real tuition balances, and support section transfers ([#362](https://github.com/yukazakiri/koakademy/issues/362)) ([ef07644](https://github.com/yukazakiri/koakademy/commit/ef07644f9abf161bd8520b85372f6105459042e8))
* **ai:** support batch and case-insensitive student name searches with full name parsing ([#353](https://github.com/yukazakiri/koakademy/issues/353)) ([a74a79c](https://github.com/yukazakiri/koakademy/commit/a74a79cdfb72d22c9dd14b510bac653a3e2ab94e))
* **ai:** support document uploads across providers and preserve model search focus ([#350](https://github.com/yukazakiri/koakademy/issues/350)) ([8066b18](https://github.com/yukazakiri/koakademy/commit/8066b188782e71642abf0922f025b8bfbfa0b9d0))
* **analytics:** resolve undefined variable crash on the analytics settings page ([#366](https://github.com/yukazakiri/koakademy/issues/366)) ([aaf1ac3](https://github.com/yukazakiri/koakademy/commit/aaf1ac34732e18839bc9ffa0dd9b836279c1ea53))
* cross-tenant access vulnerability in ResearchPaper model ([#344](https://github.com/yukazakiri/koakademy/issues/344)) ([2b9322b](https://github.com/yukazakiri/koakademy/commit/2b9322b316803150af018733d4eec408f3e6e6c1))
* **docker:** increase memory limit for wayfinder:generate in container build ([4186433](https://github.com/yukazakiri/koakademy/commit/418643360d2fa96d473200e76ba62fdc8e076b25))
* **docs:** resolve security vulnerabilities in dependencies ([58b53ea](https://github.com/yukazakiri/koakademy/commit/58b53ea82c5cb068e49387342fe1319d3879c8c7))
* enforce faculty-to-class ownership authorization in Faculty Copilot AI tools ([#348](https://github.com/yukazakiri/koakademy/issues/348)) ([2dd8c5b](https://github.com/yukazakiri/koakademy/commit/2dd8c5b93ab35accdcba547381147784544406f4))
* enforce manage_clearance permission in AI tools and student controllers ([#345](https://github.com/yukazakiri/koakademy/issues/345)) ([d4ab4b2](https://github.com/yukazakiri/koakademy/commit/d4ab4b2a71a129c55cabb54d911f4a965e88ed5a))
* **enrollments:** validate tuition IDs belong to selected student in Cashier ([#349](https://github.com/yukazakiri/koakademy/issues/349)) ([2325251](https://github.com/yukazakiri/koakademy/commit/232525185b0be7bfe6e4a742129bf77a361b8d78))
* mitigate stored XSS in student name fields with defense-in-depth sanitization ([#346](https://github.com/yukazakiri/koakademy/issues/346)) ([7cb9dbe](https://github.com/yukazakiri/koakademy/commit/7cb9dbecd93bd4178f0b10f77f90e9ff834bd2f6))
* **reports:** deduplicate CHED program lines and add inspector options ([#355](https://github.com/yukazakiri/koakademy/issues/355)) ([45c8cf9](https://github.com/yukazakiri/koakademy/commit/45c8cf94f766f2726be7efa5c3c01ccbf91eba2e))
* **reports:** guard memory limit and timeout in regulatory export job ([#357](https://github.com/yukazakiri/koakademy/issues/357)) ([c5313b8](https://github.com/yukazakiri/koakademy/commit/c5313b8be785b2450b1fcf222343f2e40d03a3c8))
* stored XSS vulnerability in Cashier transaction descriptions ([#347](https://github.com/yukazakiri/koakademy/issues/347)) ([5b1ed4d](https://github.com/yukazakiri/koakademy/commit/5b1ed4d291009956e0d3cd1c3f84dc9dcd10acde))
* **student:** improve tuition request experience ([#332](https://github.com/yukazakiri/koakademy/issues/332)) ([3b9b755](https://github.com/yukazakiri/koakademy/commit/3b9b75530eb17fc8808fbf0a9367896806600312))
* **students:** initialize active filters synchronously from props on students directory ([7d9eba3](https://github.com/yukazakiri/koakademy/commit/7d9eba3ae8250a3b5a6ef821cc1433e9309cded9))
* **students:** prevent client Ziggy route crash and bust route cache ([#374](https://github.com/yukazakiri/koakademy/issues/374)) ([be9da6c](https://github.com/yukazakiri/koakademy/commit/be9da6cc24a13ccc1435644206f4220058cc6d6a))
* **ui:** resolve white text on buttons and select triggers in light mode ([718e0de](https://github.com/yukazakiri/koakademy/commit/718e0de2164933e2077c1b311a632bf6c9c02b4c))
* update frankenphp dockerfile memory limit and student show views ([10399b6](https://github.com/yukazakiri/koakademy/commit/10399b68bd97624a13e634e192183737ad76edfe))


### Performance Improvements

* **core:** memoize global feature states and general settings instances ([b6dd815](https://github.com/yukazakiri/koakademy/commit/b6dd81546171bac0efd9bce3ed8006d3858d1bfe))
* **students:** aggregate status counts in single query and optimize fullName attribute ([5ddb450](https://github.com/yukazakiri/koakademy/commit/5ddb450858ef93c60c81117d5d4a2426a729ca8a))
* **students:** make year-level edits instant instead of a full page redirect ([#358](https://github.com/yukazakiri/koakademy/issues/358)) ([144ff9d](https://github.com/yukazakiri/koakademy/commit/144ff9dd30ad83a7bf9b4618a6dfd8c06f8c3363))
* **system-management:** optimize page load, payload size, and permission resolution ([c6c9c76](https://github.com/yukazakiri/koakademy/commit/c6c9c766d18e50842fabaed2fa9876c2d6f3e49e))


### Build System

* **deps:** bump the docker-base-images group across 1 directory with 2 updates ([#372](https://github.com/yukazakiri/koakademy/issues/372)) ([15d8c23](https://github.com/yukazakiri/koakademy/commit/15d8c231b26db0d2512581f7e3d5859f4c6fa234))
* **deps:** bump the github-actions group with 2 updates ([#364](https://github.com/yukazakiri/koakademy/issues/364)) ([cf1eccf](https://github.com/yukazakiri/koakademy/commit/cf1eccf74e747adb382cb533c75e4a6fef7a5d00))
* **deps:** update composer and npm dependencies ([9a7fc42](https://github.com/yukazakiri/koakademy/commit/9a7fc42116a44c6f6d160c16e09e7fe49382030f))


### Tests

* isolate unit tests and clean up out-of-scope tests ([8f9635b](https://github.com/yukazakiri/koakademy/commit/8f9635bed420f30683b5578b9eb197b266a44d1b))
* purge redundant and non-behavioral test suites ([09c047f](https://github.com/yukazakiri/koakademy/commit/09c047f1c02f9e0bf41a564cda4d81447be582a2))
* upgrade Laravel AI SDK to 1.0 ([#337](https://github.com/yukazakiri/koakademy/issues/337)) ([d56ffd0](https://github.com/yukazakiri/koakademy/commit/d56ffd00a836eaf705f5ca24dd6ae36d3e16b926))


### Maintenance

* **deps:** update Laravel to 13.33 ([#336](https://github.com/yukazakiri/koakademy/issues/336)) ([63ef10a](https://github.com/yukazakiri/koakademy/commit/63ef10a976b36912bf96343dc88bdf110c27c69e))
* **skills:** update project agent skills ([ab79396](https://github.com/yukazakiri/koakademy/commit/ab793961d1239e5110fab10990ab6bcdda7f20a2))

## [1.26.0](https://github.com/yukazakiri/koakademy/compare/v1.25.0...v1.26.0) (2026-09-23)


### Features

* **ai:** expand MCP server with student, subject, and enrollment tools ([#323](https://github.com/yukazakiri/koakademy/issues/323)) ([4abe9b2](https://github.com/yukazakiri/koakademy/commit/4abe9b2cae95ac296f9d71998967187c579506dd))
* **ai:** implement full-page AI chat for administrators with conversation history ([#326](https://github.com/yukazakiri/koakademy/issues/326)) ([d24f11a](https://github.com/yukazakiri/koakademy/commit/d24f11aeebd0755d006ab53727f1afccdcb7397d))
* **ai:** redesign administrator copilot workspace layout and composer ([#328](https://github.com/yukazakiri/koakademy/issues/328)) ([2824c70](https://github.com/yukazakiri/koakademy/commit/2824c701cdaa0b9430b7ef44b027ed7f1390762e))
* **settings:** make student checklist GWA calculation configurable ([#325](https://github.com/yukazakiri/koakademy/issues/325)) ([2b39be2](https://github.com/yukazakiri/koakademy/commit/2b39be257d2f5a46576279cb98c7839550ec6deb))
* **settings:** support transferee decimal scale recognition and gwa conversion ([#330](https://github.com/yukazakiri/koakademy/issues/330)) ([e4cc07d](https://github.com/yukazakiri/koakademy/commit/e4cc07ddf08f2d463b5a1d079440fb466618ee27))
* **students:** revamp directory UI and implement server-side search, filtering, and pagination ([#327](https://github.com/yukazakiri/koakademy/issues/327)) ([836024c](https://github.com/yukazakiri/koakademy/commit/836024c7b6d0eab22d260f6ec9d393456e19dd41))


### Bug Fixes

* **ai:** guard audit logging against permission failures and prevent streaming timeouts ([#331](https://github.com/yukazakiri/koakademy/issues/331)) ([a830bc8](https://github.com/yukazakiri/koakademy/commit/a830bc83424ec5b43dbc593abd2daa0eb0251d6d))
* **ai:** prevent duplicate chat send and auto-integrate MCP timetable and CRUD tools ([#329](https://github.com/yukazakiri/koakademy/issues/329)) ([47a5cbd](https://github.com/yukazakiri/koakademy/commit/47a5cbd6a9454f1d33b46c89fa237b1c45f276b4))
* **profile:** import LayoutGrid in personalization tab ([2b17614](https://github.com/yukazakiri/koakademy/commit/2b176143afcf61686b0ea492f9dc478e88300b66))

## [1.25.0](https://github.com/yukazakiri/koakademy/compare/v1.24.0...v1.25.0) (2026-09-22)


### Features

* **ai:** add admin executive agent, analytics charts, document downloads, and floating widget ([#301](https://github.com/yukazakiri/koakademy/issues/301)) ([e94e0ed](https://github.com/yukazakiri/koakademy/commit/e94e0edf3148d09f116b437062d6577170477684))
* **ai:** add class grades, attendance, faculty load, and room availability tools ([#310](https://github.com/yukazakiri/koakademy/issues/310)) ([8a72609](https://github.com/yukazakiri/koakademy/commit/8a726095bce0d8b2f4b819b973656404bc6b468d))
* **ai:** add model selector on input groups, custom API fixes, and rich error handling ([#303](https://github.com/yukazakiri/koakademy/issues/303)) ([e86b26a](https://github.com/yukazakiri/koakademy/commit/e86b26a07b90f8e2531a12b2ea59e2db1fdcf27a))
* **ai:** add SSE chunk line buffering, reasoning stream display, and general chat custom provider fallback ([#306](https://github.com/yukazakiri/koakademy/issues/306)) ([d050fa4](https://github.com/yukazakiri/koakademy/commit/d050fa4183cc494a72fc79b651fb89d23ca69cf1))
* **ai:** group models by provider, filter unconfigured models, and revamp chat input readability ([#305](https://github.com/yukazakiri/koakademy/issues/305)) ([5721929](https://github.com/yukazakiri/koakademy/commit/5721929bac0b6d238af19a0a41e640cf7d2e6f07))
* **ai:** implement Model Context Protocol (MCP) server with staff and administrator tools ([#321](https://github.com/yukazakiri/koakademy/issues/321)) ([45dd102](https://github.com/yukazakiri/koakademy/commit/45dd102d27f6fdbc249942f772717336ad01f6f8))
* **ai:** integrate ElevenLabs UI Response component and interactive Recharts visualizations ([#307](https://github.com/yukazakiri/koakademy/issues/307)) ([3a213ba](https://github.com/yukazakiri/koakademy/commit/3a213ba1a3f3145b3ea80eff2be706cac0934823))
* **ai:** integrate Laravel AI SDK with multi-provider settings and domain agents ([#300](https://github.com/yukazakiri/koakademy/issues/300)) ([03ec4bf](https://github.com/yukazakiri/koakademy/commit/03ec4bfea75f498041dd657bbc5a5afdb433d3e4))
* **ai:** integrate prompt-kit components, drop-in file upload, and academic roster tools ([#309](https://github.com/yukazakiri/koakademy/issues/309)) ([3154f80](https://github.com/yukazakiri/koakademy/commit/3154f807107dfd820905d5d6d5023aafc66c30c9))
* **ai:** integrate prompt-kit components, fix PDF table generation, and stream tool/source events ([#308](https://github.com/yukazakiri/koakademy/issues/308)) ([2f62d63](https://github.com/yukazakiri/koakademy/commit/2f62d63f347cb2797a33b86dc9f0dca82d1bb4f8))
* align student profile demographics ([#268](https://github.com/yukazakiri/koakademy/issues/268)) ([a5164be](https://github.com/yukazakiri/koakademy/commit/a5164bed52a9986c4c4bd09488427f7a9ea6bad0))
* **finance:** add versioned assessment revisions, durable payment allocations, and reports access ([#251](https://github.com/yukazakiri/koakademy/issues/251)) ([10e62b4](https://github.com/yukazakiri/koakademy/commit/10e62b4fad376298ec715c36c9ea1a2cb5d5ced5))
* **forms:** bump forms to 1.5.0 and support profile dropdown options ([#261](https://github.com/yukazakiri/koakademy/issues/261)) ([dbba270](https://github.com/yukazakiri/koakademy/commit/dbba270917df8fb1bb66d2e1bbcc864063e36e24))
* **modules:** install Forms 1.10.8 ([#288](https://github.com/yukazakiri/koakademy/issues/288)) ([be68b7a](https://github.com/yukazakiri/koakademy/commit/be68b7aa8ccc41215fa08bf74b9f5d7340068400))
* **modules:** update Forms to 1.10.10 ([#294](https://github.com/yukazakiri/koakademy/issues/294)) ([168e63b](https://github.com/yukazakiri/koakademy/commit/168e63baa5d76774a9f5beac611d1f931ff4afdc))
* **modules:** update Forms to 1.10.11 ([#295](https://github.com/yukazakiri/koakademy/issues/295)) ([d7bb585](https://github.com/yukazakiri/koakademy/commit/d7bb585aeb727721db4006f0980016f5bf5ac625))
* **modules:** update Forms to 1.10.3 ([#280](https://github.com/yukazakiri/koakademy/issues/280)) ([62b6a4f](https://github.com/yukazakiri/koakademy/commit/62b6a4f6bfec1ec4edfe72215ba2cd5f07e19a00))
* **modules:** update Forms to 1.10.9 ([#293](https://github.com/yukazakiri/koakademy/issues/293)) ([b62c835](https://github.com/yukazakiri/koakademy/commit/b62c8352e87d80c0011c68d7508e73063c8ee132))
* **observability:** configure Laravel Nightwatch ([7552e58](https://github.com/yukazakiri/koakademy/commit/7552e58f1ea47aee1769d2f6e529503d15afe7a9))
* **registrar:** dynamic per-school authority course-code registry with spreadsheet import ([#259](https://github.com/yukazakiri/koakademy/issues/259)) ([bc19b01](https://github.com/yukazakiri/koakademy/commit/bc19b0173baa323a2db04d4cd1b01c7ba96f71d6))
* **settings:** add configurable international grading policies ([#322](https://github.com/yukazakiri/koakademy/issues/322)) ([cd993c7](https://github.com/yukazakiri/koakademy/commit/cd993c72ea113523508a264c5166457eaeef3c9c))
* support Philippine profile location controls ([#269](https://github.com/yukazakiri/koakademy/issues/269)) ([ecab544](https://github.com/yukazakiri/koakademy/commit/ecab544bcf74c6c70d8b1ac57b9e0508b4c5b60f))
* support portal host aliases ([f923e52](https://github.com/yukazakiri/koakademy/commit/f923e52973a47c415a7bcd691575c5299fc61c67))


### Bug Fixes

* **ai:** add multi-format file upload support and fix portal-role undefined error ([#302](https://github.com/yukazakiri/koakademy/issues/302)) ([781491d](https://github.com/yukazakiri/koakademy/commit/781491dc5cafa9adbb54e57c11f9dcecd0f02f9a))
* **ai:** ensure formal pdf documents and download actions render reliably ([#320](https://github.com/yukazakiri/koakademy/issues/320)) ([7f95633](https://github.com/yukazakiri/koakademy/commit/7f95633d3f3eb310e8211b08e88cdfdeea058b61))
* **ai:** query faculty by first and last name instead of nonexistent name column ([#315](https://github.com/yukazakiri/koakademy/issues/315)) ([593d2ee](https://github.com/yukazakiri/koakademy/commit/593d2eefb8eb312f808e981457fc4f472b147485))
* **ai:** resolve streaming error unwrapping, model picker UX, and chat message alignment ([#312](https://github.com/yukazakiri/koakademy/issues/312)) ([544a9fe](https://github.com/yukazakiri/koakademy/commit/544a9fe4352c484a808e68bf51820b9184c7bf09))
* **ai:** restore streamdown streaming response, inline thinking indicator, and model fallback ([#314](https://github.com/yukazakiri/koakademy/issues/314)) ([de0d6e9](https://github.com/yukazakiri/koakademy/commit/de0d6e9430259c69f5d5910282117b1d8d5d611f))
* **ai:** scope class enrollments, schedules, grades, and attendance tools to active academic period ([#317](https://github.com/yukazakiri/koakademy/issues/317)) ([0131b3c](https://github.com/yukazakiri/koakademy/commit/0131b3cadbf0bd8a293b1e80ac60a80a38c103a8))
* **ai:** stabilize prompt-kit deployment build and chart types ([#311](https://github.com/yukazakiri/koakademy/issues/311)) ([995f524](https://github.com/yukazakiri/koakademy/commit/995f5242f352877a098d86250638d55e282bcd83))
* **ai:** stream chunks via explicit echo and flush for Octane and FrankenPHP ([#304](https://github.com/yukazakiri/koakademy/issues/304)) ([33f90dc](https://github.com/yukazakiri/koakademy/commit/33f90dc89f92ab84369440f82d3e82eb8a556519))
* **auth:** eagerly save session after passkey login to prevent race condition ([caa433a](https://github.com/yukazakiri/koakademy/commit/caa433aa87877a770629269a241a78bca00baffd))
* **auth:** redirect passkey authentication directly to user dashboard ([0ef5174](https://github.com/yukazakiri/koakademy/commit/0ef5174fc809aad070dca3e30786564029bc9055))
* **auth:** support Account authenticatable in gate and fix portal login 500 errors ([36ac285](https://github.com/yukazakiri/koakademy/commit/36ac28550adba0c23cccbbb9560739abf0922359))
* **ched:** recalculate enrollment summary total ([#273](https://github.com/yukazakiri/koakademy/issues/273)) ([f537cf9](https://github.com/yukazakiri/koakademy/commit/f537cf935951fbeea9a84d074c6c1ceef11f0e66))
* **classes:** prevent index page reload loop ([#316](https://github.com/yukazakiri/koakademy/issues/316)) ([0784be0](https://github.com/yukazakiri/koakademy/commit/0784be063bc8795ac1192a89cf076d0cabb1a86d))
* **curriculum:** preserve subject form focus ([8f7af77](https://github.com/yukazakiri/koakademy/commit/8f7af7721175d3f3641cb222504bb98877aa72a7))
* **docker:** drop build-time Forms refresh that fails GitHub auth ([#299](https://github.com/yukazakiri/koakademy/issues/299)) ([9c42347](https://github.com/yukazakiri/koakademy/commit/9c423476e36b16e7d7bedbcd83a61f81be8ee040))
* **docker:** include production node_modules for Inertia SSR ([#264](https://github.com/yukazakiri/koakademy/issues/264)) ([56d5866](https://github.com/yukazakiri/koakademy/commit/56d58666c3ec3e5b7fe9535f168f5d235d800177))
* **docker:** support zero-downtime workers ([5ee4be2](https://github.com/yukazakiri/koakademy/commit/5ee4be2ee7ba8a7311146d081afe75b957798ade))
* **modules:** install Forms 1.10.1 ([#275](https://github.com/yukazakiri/koakademy/issues/275)) ([b58173b](https://github.com/yukazakiri/koakademy/commit/b58173b843ce54defd63f435d581ec0cd39d945b))
* **modules:** install Forms 1.10.2 ([#277](https://github.com/yukazakiri/koakademy/issues/277)) ([c3ba92a](https://github.com/yukazakiri/koakademy/commit/c3ba92aa8d04a5f5053d21dd63e676e887713620))
* **modules:** require Forms 1.10.0 ([#274](https://github.com/yukazakiri/koakademy/issues/274)) ([0204963](https://github.com/yukazakiri/koakademy/commit/0204963551d9191e9ad4dd0bf4adf729fa28a0a5))
* **modules:** update Forms to 1.10.12 ([01d8fc9](https://github.com/yukazakiri/koakademy/commit/01d8fc94ef7511c169c473912c30887cc6a75576))
* **modules:** update Forms to 1.10.4 ([#282](https://github.com/yukazakiri/koakademy/issues/282)) ([b56829d](https://github.com/yukazakiri/koakademy/commit/b56829dbfafec75a5c1654c96c0c6e9b695d08f7))
* **modules:** update Forms to 1.10.5 ([#283](https://github.com/yukazakiri/koakademy/issues/283)) ([ba0e80d](https://github.com/yukazakiri/koakademy/commit/ba0e80d20f139c1a650ebf17f31f5a0aedd9e377))
* **modules:** update Forms to 1.10.6 ([#286](https://github.com/yukazakiri/koakademy/issues/286)) ([0603b9e](https://github.com/yukazakiri/koakademy/commit/0603b9efb0dc75bf9bc2d2c4b04e20cf3bd2f684))
* **modules:** update Forms to 1.10.7 ([#287](https://github.com/yukazakiri/koakademy/issues/287)) ([cf01f2d](https://github.com/yukazakiri/koakademy/commit/cf01f2d19dbf9096db2eaa05c0a7137c47376be4))
* **routes:** register unconstrained routes when portal or admin host is empty ([3731285](https://github.com/yukazakiri/koakademy/commit/3731285224fb56e9b0eec4c1ee79f6d9eacdebea))
* **ssr:** supply ziggy route configuration and localstorage polyfill for inertia ssr ([#313](https://github.com/yukazakiri/koakademy/issues/313)) ([7dffc9f](https://github.com/yukazakiri/koakademy/commit/7dffc9fcefe17832b6a003964ff3c476b744ce2e))
* **students:** align checklist status with grades ([661bbba](https://github.com/yukazakiri/koakademy/commit/661bbbae47314291db523782006ddfd52f37c29a))


### Build System

* **deps:** bump node from `367679c` to `cd9f682` in /docker in the docker-base-images group ([#290](https://github.com/yukazakiri/koakademy/issues/290)) ([e252390](https://github.com/yukazakiri/koakademy/commit/e2523906622d655ebc727e820261795680026f48))
* **deps:** bump resend/resend-laravel from 1.4.0 to 1.5.0 in the composer-minor group ([#319](https://github.com/yukazakiri/koakademy/issues/319)) ([0391ef4](https://github.com/yukazakiri/koakademy/commit/0391ef4e7afda15f796cdbfc5dd670b695d44b95))
* **deps:** bump the composer-patch group across 1 directory with 7 updates ([#318](https://github.com/yukazakiri/koakademy/issues/318)) ([6d1233b](https://github.com/yukazakiri/koakademy/commit/6d1233bf5e1a7b52d0c89ebca361a06bc1b735a6))
* **deps:** include horizon in lockfile and drop unauthenticated runtime require ([0980122](https://github.com/yukazakiri/koakademy/commit/09801228768aa2e8396c1bb57f07225dba9a058f))
* **deps:** revamp dependabot grouping and scheduling ([f6ca4d7](https://github.com/yukazakiri/koakademy/commit/f6ca4d734376e01c570baa078f69844a29f7d89a))
* **modules:** bump koakademy/forms from 1.10.12 to 1.10.13 ([#298](https://github.com/yukazakiri/koakademy/issues/298)) ([3f73568](https://github.com/yukazakiri/koakademy/commit/3f735681c4cf2676b7ac68f094750d9679ce674b))
* **modules:** bump koakademy/forms from 1.4.0 to 1.5.0 in the koakademy-modules group ([#262](https://github.com/yukazakiri/koakademy/issues/262)) ([36508cb](https://github.com/yukazakiri/koakademy/commit/36508cb73e3aa6826a55ab3c174f4667df4538a8))
* **modules:** bump koakademy/forms to 1.6.0 ([#265](https://github.com/yukazakiri/koakademy/issues/265)) ([6d07505](https://github.com/yukazakiri/koakademy/commit/6d075052f704d9b7a10219a57233adad57fc4dd6))
* **modules:** bump marcelweidum/filament-passkeys from 4.0.6 to 4.0.7 ([#245](https://github.com/yukazakiri/koakademy/issues/245)) ([214a17f](https://github.com/yukazakiri/koakademy/commit/214a17fcf0e5d560aad13a11371b71a211e7f294))


### Documentation

* **self-hosting:** document zero-downtime Dokploy and bare VPS runbooks ([ccde293](https://github.com/yukazakiri/koakademy/commit/ccde293bccbb0820b3d4c6df210f1a0d985147f1))
* **vps:** add systemd deployment units ([21fe26c](https://github.com/yukazakiri/koakademy/commit/21fe26c900c69664306928c91a8459fd2b844f6c))


### Tests

* **ched:** isolate queued export progress events ([#272](https://github.com/yukazakiri/koakademy/issues/272)) ([b222767](https://github.com/yukazakiri/koakademy/commit/b22276747ad20df341f0503682177fd6623fd695))
* **forms:** fix relationship option casing and Pint formatting ([5c0989c](https://github.com/yukazakiri/koakademy/commit/5c0989c33f5b491c4820896ee1526bd332c4df73))


### Styles

* fix Pint formatting in Nightwatch config ([b2c5b8f](https://github.com/yukazakiri/koakademy/commit/b2c5b8fd8c5d5f87270bef81146619d6268e5206))


### Maintenance

* **deps:** update dependencies and refresh lockfiles ([a3b96fa](https://github.com/yukazakiri/koakademy/commit/a3b96fa783b01ea1773a184e4c4adb3ceff194ac))
* update Forms to 1.10.0 ([#271](https://github.com/yukazakiri/koakademy/issues/271)) ([d216dd4](https://github.com/yukazakiri/koakademy/commit/d216dd404c5dd55bdbd26a79427f58a1b6990cde))
* update Forms to 1.9.0 ([#270](https://github.com/yukazakiri/koakademy/issues/270)) ([9249c04](https://github.com/yukazakiri/koakademy/commit/9249c0412cb1e59c33530186770700b798d5be04))

## [1.24.0](https://github.com/yukazakiri/koakademy/compare/v1.23.0...v1.24.0) (2026-09-08)


### Features

* **admin:** add Boneyard skeleton loading system ([#215](https://github.com/yukazakiri/koakademy/issues/215)) ([9c1641f](https://github.com/yukazakiri/koakademy/commit/9c1641fbc598932759d581a84dc257fd5caa327f))
* **admin:** multi-provider error reporting settings ([#222](https://github.com/yukazakiri/koakademy/issues/222)) ([0c1f07e](https://github.com/yukazakiri/koakademy/commit/0c1f07e2e584ee9db770b574dd71755b9331da6b))
* **api:** add mobile API foundation ([#223](https://github.com/yukazakiri/koakademy/issues/223)) ([65f3f09](https://github.com/yukazakiri/koakademy/commit/65f3f099b0121aa58893a38fad1e5d51d0dd73a6))
* **ched:** add course reporting metadata ([68e99d3](https://github.com/yukazakiri/koakademy/commit/68e99d393c9dcd0f0e88db0ceecf4dce250becaa))
* **curriculum:** add CHED worksheet metadata ([#225](https://github.com/yukazakiri/koakademy/issues/225)) ([055ad65](https://github.com/yukazakiri/koakademy/commit/055ad6500441e354a6a567a1f4910c8e6a6639d5))
* **dependabot:** enable manual workflow dispatch for all ecosystems ([8b8d153](https://github.com/yukazakiri/koakademy/commit/8b8d1537e713956592536808358a2be94873277a))
* **registrar:** redesign reports page with orientation-adaptive studio layout ([#241](https://github.com/yukazakiri/koakademy/issues/241)) ([435817f](https://github.com/yukazakiri/koakademy/commit/435817fd0f1514b639e7544802a188e156a5ea5b))
* **reports:** add configurable regulatory reporting providers ([#224](https://github.com/yukazakiri/koakademy/issues/224)) ([3c8a85b](https://github.com/yukazakiri/koakademy/commit/3c8a85bb8b1c94cd1373313846d61afb605b675e))
* **reports:** complete and queue CHED workbook exports ([#233](https://github.com/yukazakiri/koakademy/issues/233)) ([befe002](https://github.com/yukazakiri/koakademy/commit/befe0024bd1e9728deef0d9d55e36bb04ca64caf))
* **reports:** make regulatory providers configurable ([ebaf613](https://github.com/yukazakiri/koakademy/commit/ebaf61352f839341b2845b7c4e67b7e5c642f719))
* **reports:** separate CHED exports on the default queue ([#234](https://github.com/yukazakiri/koakademy/issues/234)) ([a1d6aaf](https://github.com/yukazakiri/koakademy/commit/a1d6aaf18ccfbe477f2509a7820b89ae01dc08c4))
* **schools:** validate country codes in managed school flows ([81b5c58](https://github.com/yukazakiri/koakademy/commit/81b5c581f063903524f3e50f36b15737719daded))
* **setup:** capture school country code ([dbf4b26](https://github.com/yukazakiri/koakademy/commit/dbf4b2688d5c7f280f51b709a9846da1d59500e6))
* **system-management:** redesign layouts and implement blueprint studio stage forms ([#248](https://github.com/yukazakiri/koakademy/issues/248)) ([74892c3](https://github.com/yukazakiri/koakademy/commit/74892c3d2936aba16b9c73badab21f3c04e2286e))
* **ui-ux-pro-max:** Add design intelligence skill ([374f22e](https://github.com/yukazakiri/koakademy/commit/374f22ea53422133a074bc15054e3112489a4667))


### Bug Fixes

* **admin:** stabilize SSR navigation ([#237](https://github.com/yukazakiri/koakademy/issues/237)) ([bf0d054](https://github.com/yukazakiri/koakademy/commit/bf0d054c594bd8ce7d1093e25fb449e859ba3fca))
* **classes:** guard against undefined options on administrator classes index ([#250](https://github.com/yukazakiri/koakademy/issues/250)) ([e8ed2c9](https://github.com/yukazakiri/koakademy/commit/e8ed2c90e67f30d5758f80d5681eebe3ffb5ca21))
* **dependabot:** remove unsupported workflow dispatch keys ([d304518](https://github.com/yukazakiri/koakademy/commit/d30451811fcca3e866e691cfe3dbc86b8e733d5d))
* **deps:** resolve forms package from Packagist ([1d0816a](https://github.com/yukazakiri/koakademy/commit/1d0816aa7c5fd7d40cd39cc0d8eba6806eb4b042))
* **deps:** restore automatic module updates ([0f91145](https://github.com/yukazakiri/koakademy/commit/0f911451c2cae552bfcdc0eb977bb9c0e9b74a28))
* **forms:** hide portal nav on standalone forms ([#235](https://github.com/yukazakiri/koakademy/issues/235)) ([6e994b7](https://github.com/yukazakiri/koakademy/commit/6e994b797c0483fff681f48829d78c6bfaebe37b))
* **library:** fix book creation authorization and align Filament schemas with database ([#240](https://github.com/yukazakiri/koakademy/issues/240)) ([efa45d2](https://github.com/yukazakiri/koakademy/commit/efa45d2d3bd94eaafee402f9c684fd4b88cba7bf))
* **library:** make administrator book creation clickable ([#242](https://github.com/yukazakiri/koakademy/issues/242)) ([ec93af2](https://github.com/yukazakiri/koakademy/commit/ec93af2092bbebee41d8ef47ae8d124fa46d44d8))
* **library:** surface book creation failures ([#249](https://github.com/yukazakiri/koakademy/issues/249)) ([6bdca43](https://github.com/yukazakiri/koakademy/commit/6bdca430bd733d70750aef757e8875c1289b2d78))
* **profile:** allow non-reporting student tab saves ([#216](https://github.com/yukazakiri/koakademy/issues/216)) ([ad88288](https://github.com/yukazakiri/koakademy/commit/ad88288f7afdaa593c14890e2c3bdee3ffaf2ca8))
* **reports:** cast CHED course join keys ([#232](https://github.com/yukazakiri/koakademy/issues/232)) ([e5b16b9](https://github.com/yukazakiri/koakademy/commit/e5b16b94d9c17f852c0fd9ef997c43d3fb81f75c))
* **reports:** support PostgreSQL CHED enrollment joins ([#231](https://github.com/yukazakiri/koakademy/issues/231)) ([788b65c](https://github.com/yukazakiri/koakademy/commit/788b65cc3b9e206d629f59d75b389256c35d77df))


### Performance Improvements

* **admin:** optimize Inertia navigation ([654a53f](https://github.com/yukazakiri/koakademy/commit/654a53fe03a940b6848af17f3618690cf0a9fc19))
* **students:** optimize Records navigation and table ([3a67664](https://github.com/yukazakiri/koakademy/commit/3a67664ac3a7eea30537f3624448464627a9c2ce))


### Build System

* **deps:** bump actions/deploy-pages from 5.0.0 to 5.0.1 in the github-actions group ([#230](https://github.com/yukazakiri/koakademy/issues/230)) ([265d49d](https://github.com/yukazakiri/koakademy/commit/265d49d828565048dc14707e06cf02320646df24))
* **deps:** bump composer from `8fa35f4` to `d8f6343` in /docker in the docker-base-images group ([#227](https://github.com/yukazakiri/koakademy/issues/227)) ([740bc3d](https://github.com/yukazakiri/koakademy/commit/740bc3dd6d34af3382b1ed3faac5b4740df8998c))
* **deps:** bump the docker-base-images group in /docker with 2 updates ([#218](https://github.com/yukazakiri/koakademy/issues/218)) ([9294cc2](https://github.com/yukazakiri/koakademy/commit/9294cc23001a637b0d2629ec9ffb4780709f635b))
* **deps:** bump the docker-base-images group in /docker with 3 updates ([#214](https://github.com/yukazakiri/koakademy/issues/214)) ([4087375](https://github.com/yukazakiri/koakademy/commit/4087375046e3dea44a0c1fab7684508e5dbbabda))
* **deps:** configure Dependabot for Composer ecosystem ([#217](https://github.com/yukazakiri/koakademy/issues/217)) ([0dc529c](https://github.com/yukazakiri/koakademy/commit/0dc529cac78d5dbd7894780e11f41049768807de))
* **modules:** align forms metadata with 1.1.3 ([a073b95](https://github.com/yukazakiri/koakademy/commit/a073b9520deab74b0b28740e0c8f12d626f2a170))
* **modules:** bump alizharb/filament-activity-log from 1.5.0 to 2.0.0 ([#220](https://github.com/yukazakiri/koakademy/issues/220)) ([8f82787](https://github.com/yukazakiri/koakademy/commit/8f82787ac327720313402a52751cb2e2330f0445))
* **modules:** bump cweagans/composer-patches from 1.7.3 to 2.0.0 ([#221](https://github.com/yukazakiri/koakademy/issues/221)) ([27422af](https://github.com/yukazakiri/koakademy/commit/27422af88fc3df24611bc0b119f10e6542be2b53))
* **modules:** bump inertiajs/inertia-laravel from 3.3.1 to 3.3.2 ([#229](https://github.com/yukazakiri/koakademy/issues/229)) ([56fca34](https://github.com/yukazakiri/koakademy/commit/56fca34ff4758cc5cb1ab02f7da0f1d6626f1fd5))
* **modules:** bump inertiajs/inertia-laravel from 3.3.2 to 3.3.3 ([#239](https://github.com/yukazakiri/koakademy/issues/239)) ([ff36cfd](https://github.com/yukazakiri/koakademy/commit/ff36cfd1fe8820042980b929f71dbb69d4200b7b))
* **modules:** bump laravel/boost from 2.7.0 to 2.7.1 ([#244](https://github.com/yukazakiri/koakademy/issues/244)) ([8733589](https://github.com/yukazakiri/koakademy/commit/873358986466ae763b26d14e3e5b2bcdbdc595e6))
* **modules:** bump laravel/pao from 1.1.4 to 1.1.5 ([#243](https://github.com/yukazakiri/koakademy/issues/243)) ([0f1ca0b](https://github.com/yukazakiri/koakademy/commit/0f1ca0bf11b588ad714fcef90e53c6b0b14a4ea7))
* **modules:** bump laravel/pint from 1.30.5 to 1.31.0 ([#247](https://github.com/yukazakiri/koakademy/issues/247)) ([877a304](https://github.com/yukazakiri/koakademy/commit/877a304e63225559719d1f105b5ffb042b6a565f))
* **modules:** bump pestphp/pest from 5.1.3 to 5.1.4 ([#246](https://github.com/yukazakiri/koakademy/issues/246)) ([db62d88](https://github.com/yukazakiri/koakademy/commit/db62d88e6965773091a98edcec88675d6af7ee97))
* **modules:** bump pestphp/pest-plugin-evals from 5.0.2 to 5.0.3 ([#236](https://github.com/yukazakiri/koakademy/issues/236)) ([2577d73](https://github.com/yukazakiri/koakademy/commit/2577d7396a287e18c649f7217cccd983e23ee1dc))
* **modules:** bump rector/rector from 2.6.5 to 2.6.6 ([#228](https://github.com/yukazakiri/koakademy/issues/228)) ([6e265b4](https://github.com/yukazakiri/koakademy/commit/6e265b4e5873b894376d0b4ab6f90e5860f7e805))
* **modules:** bump shuvroroy/filament-spatie-laravel-backup from 3.4.0 to 4.0.2 ([#219](https://github.com/yukazakiri/koakademy/issues/219)) ([9326f54](https://github.com/yukazakiri/koakademy/commit/9326f549fc04057c17ee30b9031523dcef7960b7))
* **modules:** publish forms metadata as 1.1.4 ([d451c18](https://github.com/yukazakiri/koakademy/commit/d451c1814186b0419f06408dc2008a34d14b4dc7))
* **modules:** refresh forms on image builds ([0f4c7db](https://github.com/yukazakiri/koakademy/commit/0f4c7dbda0293c9ec8a0e25b83c822e1304fd7e6))
* **modules:** update forms builder notifications ([34dd6e5](https://github.com/yukazakiri/koakademy/commit/34dd6e55fcbe33ff0156f75a5a26a20602ec247a))
* **modules:** update forms editor experience ([ceefa49](https://github.com/yukazakiri/koakademy/commit/ceefa49c5eff8a351490cbd05fbe8b27a6da0fe1))
* **modules:** update forms guest prefill ([2455033](https://github.com/yukazakiri/koakademy/commit/245503363127016144204ee5802bfb7091d1be67))
* **modules:** update forms manual review fallback ([5e0d043](https://github.com/yukazakiri/koakademy/commit/5e0d043154b83e1827ffc70fc8acec353a6782bb))
* **modules:** update forms preview fix ([037c662](https://github.com/yukazakiri/koakademy/commit/037c6629e1fb86e4d396a9ac3f23f9b9e02f3541))
* **modules:** update forms profile flow ([dbfcd06](https://github.com/yukazakiri/koakademy/commit/dbfcd06275674ff9845157fe86d61ba28b9895f7))
* **modules:** update forms student experience ([20bb4f1](https://github.com/yukazakiri/koakademy/commit/20bb4f1a498880419f6d5e13f907618f84f3dd31))
* **modules:** update forms to 1.1.1 ([b8fd71f](https://github.com/yukazakiri/koakademy/commit/b8fd71fb988a01b445eb9aae3363b189ba6716a9))
* **modules:** upgrade forms to 1.1.2 ([7c045c4](https://github.com/yukazakiri/koakademy/commit/7c045c4552225fe9e650bf4f1c8e952e6ac8d0c9))


### Documentation

* overhaul documentation site and expand self-hosting guides ([78eaf25](https://github.com/yukazakiri/koakademy/commit/78eaf252a7ee09c7f34e505f4f2190756f8e9404))


### Tests

* remove duplicate Pest test case binding ([2ea1c1b](https://github.com/yukazakiri/koakademy/commit/2ea1c1b7120abf2bb27663d3f74d589b59cb711c))
* remove redundant feature test bindings ([5a533af](https://github.com/yukazakiri/koakademy/commit/5a533afcafe620803845d22278c3a1eba73a6042))


### Maintenance

* **deps:** update composer dependencies ([eb7d368](https://github.com/yukazakiri/koakademy/commit/eb7d368d1ac502d9dae9c47f9e3a4bc1e3ca8c37))

## [1.23.0](https://github.com/yukazakiri/koakademy/compare/v1.22.0...v1.23.0) (2026-08-27)


### Features

* **forms:** add online forms package ([bc528c1](https://github.com/yukazakiri/koakademy/commit/bc528c1956f5c080722a6e8dd7650ed9d956a08d))
* **marketplace:** add guided module updates ([#212](https://github.com/yukazakiri/koakademy/issues/212)) ([26016ec](https://github.com/yukazakiri/koakademy/commit/26016ec3fdb4f5ef02eeba4c1f80c57be9b45f59))
* **modules:** persist marketplace activation state ([#211](https://github.com/yukazakiri/koakademy/issues/211)) ([b203c56](https://github.com/yukazakiri/koakademy/commit/b203c56ceaa804205dea8d8e377bdc57b7bc600c))


### Bug Fixes

* **modules:** accept edge core versions for compatibility ([51c6ad1](https://github.com/yukazakiri/koakademy/commit/51c6ad16398b2ea3728e01d57ae3344ee736af49))
* **modules:** show Composer module pages in admin navigation ([27a46bc](https://github.com/yukazakiri/koakademy/commit/27a46bc21069820ad4ec285e9cc7c4e7e1676e61))


### Documentation

* **modules:** add standalone module creation guide ([84bc9ef](https://github.com/yukazakiri/koakademy/commit/84bc9ef9b8be563a19c24a7364b6fd294bae2b9c))
* **modules:** document registry and deployment lifecycle ([1a22915](https://github.com/yukazakiri/koakademy/commit/1a229158d87e6988b0fab7032a49bdb2769f0fc2))

## [1.22.0](https://github.com/yukazakiri/koakademy/compare/v1.21.0...v1.22.0) (2026-08-26)


### Features

* **modules:** load vendor module pages in host build ([a939e21](https://github.com/yukazakiri/koakademy/commit/a939e21aba627a2a9fae338f8975a3dada84906f))

## [1.21.0](https://github.com/yukazakiri/koakademy/compare/v1.20.1...v1.21.0) (2026-08-26)


### Features

* **admin-users:** redesign user management interface ([de98596](https://github.com/yukazakiri/koakademy/commit/de985968cabde1bb98a909305bd793de2851bdf9))
* **auth:** assign students to record organization ([#207](https://github.com/yukazakiri/koakademy/issues/207)) ([959627f](https://github.com/yukazakiri/koakademy/commit/959627f2286cb2fe1a1c49a02cdff04acb5539ab))
* **curriculum:** add safe program table management ([d11d9f1](https://github.com/yukazakiri/koakademy/commit/d11d9f149edb9455fbdf68a0b87d7a5a1ee0a16f))
* **curriculum:** redesign program management studio ([#205](https://github.com/yukazakiri/koakademy/issues/205)) ([0f53b9b](https://github.com/yukazakiri/koakademy/commit/0f53b9b8b2b09c4913735130abe42e8c1fc91b9f))
* **curriculum:** support dynamic pathways and TESDA diplomas ([6c00962](https://github.com/yukazakiri/koakademy/commit/6c0096274537a2c542ff45ef32b358e17ba5f444))
* **curriculum:** unify workspace and program catalog ([#206](https://github.com/yukazakiri/koakademy/issues/206)) ([0e95257](https://github.com/yukazakiri/koakademy/commit/0e95257cee15743c6780b9e1f2d3e50a9ea17dd8))
* **enrollments:** revamp enrollment table ([efaee2d](https://github.com/yukazakiri/koakademy/commit/efaee2d171a581c655aaed5640851f590233af98))
* **enrollments:** surface review actions in header ([ea24f45](https://github.com/yukazakiri/koakademy/commit/ea24f45ba0892d321d13761c4c74913b1630fb4b))
* **installer:** streamline self-hosted swarm setup ([e5fc3fa](https://github.com/yukazakiri/koakademy/commit/e5fc3fa6027c631b958b8fa53a925e4709eae939))
* **modules:** enable marketplace with persistent module states ([5b891cc](https://github.com/yukazakiri/koakademy/commit/5b891cc2650e1cff6b7e835bb2b2da3107bb3b54))
* publish Composer module registry integration ([2007019](https://github.com/yukazakiri/koakademy/commit/20070190e3ff32de59c48c6b7e1a7978bf59d1e4))


### Bug Fixes

* **docker:** normalize quoted deployment environment values ([a1970ac](https://github.com/yukazakiri/koakademy/commit/a1970acbcfaa523ce32de2f8a6ed5b0e663a126e))
* **exports:** match Excel styles contract ([676f722](https://github.com/yukazakiri/koakademy/commit/676f722ba056e18f5b89b378380402391f8aff2e))
* **exports:** skip enrollments without students ([39228f1](https://github.com/yukazakiri/koakademy/commit/39228f16a31f5bb9f6adf744a434d4e145b8deb0))
* expose module registry settings in Swarm stacks ([d72b761](https://github.com/yukazakiri/koakademy/commit/d72b761c8cf20daa0bbbf9e1f69100f52dac2cf9))


### Maintenance

* **data:** replace real-world locations with samples ([782e165](https://github.com/yukazakiri/koakademy/commit/782e165dcdf1459870be46f559fc1609b968b15d))

## [1.20.1](https://github.com/yukazakiri/koakademy/compare/v1.20.0...v1.20.1) (2026-08-24)


### Bug Fixes

* **build:** provide Telescope connection fallback ([4ae32f4](https://github.com/yukazakiri/koakademy/commit/4ae32f4a462a564ea8cfa4f3860eb6e6f91349cf))
* **delivery:** use public environment release asset name ([9854d2a](https://github.com/yukazakiri/koakademy/commit/9854d2a30406fcd103a3f56b0d7eb69c861e105f))
* **docker:** authenticate Redis readiness check ([8f7eafb](https://github.com/yukazakiri/koakademy/commit/8f7eafbd757f4bade027ecf2e18dfdf10a9c8146))
* **installer:** allow edge installs without a domain ([f2f0e46](https://github.com/yukazakiri/koakademy/commit/f2f0e464e56d4105031c23dfccb228ad7e5c11ce))
* **installer:** preserve HTTP asset URLs in direct mode ([9dc361c](https://github.com/yukazakiri/koakademy/commit/9dc361ce886f77d28e20a5816a901d0fcc82f8e8))
* **installer:** remove unsupported Swarm stack name ([755c117](https://github.com/yukazakiri/koakademy/commit/755c1170ae9873c35587204810a16f1695fd1f5f))
* **installer:** repair local mail address on resume ([cb418c8](https://github.com/yukazakiri/koakademy/commit/cb418c86b0e4da48621626a8b1a7f3031f4dc7ba))
* **installer:** resume with latest edge assets ([7f0997f](https://github.com/yukazakiri/koakademy/commit/7f0997fbb8bdaf14e182f92365ced69bbcf759e9))
* **installer:** reuse app database for Pulse ([da7807a](https://github.com/yukazakiri/koakademy/commit/da7807a2952663b6a5170c49849341efc55a61e6))
* **installer:** run jobs against PostgreSQL ([d0820ea](https://github.com/yukazakiri/koakademy/commit/d0820ea87e26ae90dd8af62fc6c92f3d552956e1))

## [1.20.0](https://github.com/yukazakiri/koakademy/compare/v1.19.1...v1.20.0) (2026-08-24)


### Features

* **faculty:** add configurable fields and bulk imports ([#201](https://github.com/yukazakiri/koakademy/issues/201)) ([b0f128f](https://github.com/yukazakiri/koakademy/commit/b0f128f4f41bf911f24cd78d88b89c6b6ba95a23))
* **faculty:** improve bulk import review ([#202](https://github.com/yukazakiri/koakademy/issues/202)) ([1921045](https://github.com/yukazakiri/koakademy/commit/192104567b33fbe37a9e5dd2ad710654888a5768))
* **finance:** add student tuition update requests ([#191](https://github.com/yukazakiri/koakademy/issues/191)) ([ffe5f8f](https://github.com/yukazakiri/koakademy/commit/ffe5f8ff267b341612962bfebd02c7906b2bd92d))
* **finance:** add tuition adjustment spreadsheet imports ([#193](https://github.com/yukazakiri/koakademy/issues/193)) ([0b39dfa](https://github.com/yukazakiri/koakademy/commit/0b39dfafd525b755200214fb6780648199d92997))
* **finance:** clarify tuition adjustment template ([326ac3e](https://github.com/yukazakiri/koakademy/commit/326ac3e012b99f289823658d84ddca8f35cf1e9f))
* **installer:** add stable and edge channels ([882f432](https://github.com/yukazakiri/koakademy/commit/882f43236d7def04ec15d7a238d84098194abd58))
* **registrar:** add bulk student profile updates ([#197](https://github.com/yukazakiri/koakademy/issues/197)) ([91ad57b](https://github.com/yukazakiri/koakademy/commit/91ad57ba8a106dd6e7c1e0d617e80da6d7f316d2))
* **registrar:** add CHED Form B/C analytics ([#194](https://github.com/yukazakiri/koakademy/issues/194)) ([03ec616](https://github.com/yukazakiri/koakademy/commit/03ec616c978a2d5a28e09333efbf394db20039c0))
* **registrar:** add configurable document studio ([#200](https://github.com/yukazakiri/koakademy/issues/200)) ([eb05396](https://github.com/yukazakiri/koakademy/commit/eb05396d6bbf7faceb2f66c41851e1204a9c8fa2))
* **registrar:** redesign analytics dashboard tables ([f53e3b3](https://github.com/yukazakiri/koakademy/commit/f53e3b3b3a3b570a4c464c7c394e8955175965cd))
* **student-profile:** add reporting completion flow ([#189](https://github.com/yukazakiri/koakademy/issues/189)) ([14b6aee](https://github.com/yukazakiri/koakademy/commit/14b6aee1224bba9199a2bb40431472f584e1efe9))
* **student-profile:** guide incomplete fields ([#190](https://github.com/yukazakiri/koakademy/issues/190)) ([98e38b6](https://github.com/yukazakiri/koakademy/commit/98e38b60401cdd50fbe9e5a350a5a89b922956af))


### Bug Fixes

* **build:** sync npm lockfile with package manifest ([199b59f](https://github.com/yukazakiri/koakademy/commit/199b59f83a9e853616ec704afe437feacb1758c8))
* **delivery:** publish complete installer bundle ([4ce8c41](https://github.com/yukazakiri/koakademy/commit/4ce8c41d9788ae657e076abe20be1d7c562db0b9))
* **docker:** enable automatic migrations by default ([22414f9](https://github.com/yukazakiri/koakademy/commit/22414f91881b74cb70443e8c2cc1f59da2c408c7))
* **enrollment:** make social links optional ([#187](https://github.com/yukazakiri/koakademy/issues/187)) ([162cb01](https://github.com/yukazakiri/koakademy/commit/162cb01fcb7ca5687d8e6dca8139d650e0216d94))
* **finance:** load all tuition adjustment rows ([237dcd0](https://github.com/yukazakiri/koakademy/commit/237dcd04015d9ac0b3848577035f890d18c97782))
* **finance:** support Laravel Excel v4 markers ([4ea46fc](https://github.com/yukazakiri/koakademy/commit/4ea46fc5d8ab89fbdf5a5e46ae6d32e621135ff1))
* **registrar:** complete analytics exports ([#195](https://github.com/yukazakiri/koakademy/issues/195)) ([5b3463e](https://github.com/yukazakiri/koakademy/commit/5b3463e32b750914b9b611465c081d6067158a61))
* **registrar:** default analytics to fourth year ([#196](https://github.com/yukazakiri/koakademy/issues/196)) ([d7cae52](https://github.com/yukazakiri/koakademy/commit/d7cae52468d5edcdd9b930289ec08ede2310d0d8))
* **tuition:** link maintenance notice to issue reporting ([#192](https://github.com/yukazakiri/koakademy/issues/192)) ([bc5a119](https://github.com/yukazakiri/koakademy/commit/bc5a119659533bced97b5020dfbdd26ac15a6497))
* **ui:** constrain environment indicator labels ([48fffd0](https://github.com/yukazakiri/koakademy/commit/48fffd0529f284656ad0a02a22362c5467079644))


### Build System

* **deps:** bump docker/setup-buildx-action from 4.2.0 to 4.3.0 in the github-actions group ([#198](https://github.com/yukazakiri/koakademy/issues/198)) ([7807736](https://github.com/yukazakiri/koakademy/commit/780773627aef4b6efb650300c7b10eed4478c6d7))
* **deps:** bump dunglas/frankenphp from `ee14233` to `e2fb833` in /docker in the docker-base-images group ([#199](https://github.com/yukazakiri/koakademy/issues/199)) ([1f0f2d6](https://github.com/yukazakiri/koakademy/commit/1f0f2d67e23f1ee3333059d39bcc87c78fd16e98))


### Documentation

* rewrite and reorganize README.md ([2083e38](https://github.com/yukazakiri/koakademy/commit/2083e38cf52f43feceefd0a3a63d2f6d21e377db))


### Code Refactoring

* **admin:** simplify administrator navigation labels ([e478517](https://github.com/yukazakiri/koakademy/commit/e4785177de8787b5d0ad2f6c10f6f7ea91d5578b))


### Maintenance

* **deps:** refresh frontend and PHP lockfiles ([9f06d04](https://github.com/yukazakiri/koakademy/commit/9f06d04502c3a1c4d4bad5eae34979cdbaa0b312))
* **tests:** remove unrelated unit tests ([d1144ab](https://github.com/yukazakiri/koakademy/commit/d1144abea7000886bb5cecb3edb21eccd0d54e81))

## [Unreleased]

- Add explicit `--stable` and `edge` installer channels. Stable resolves a
  checksummed published release; edge follows the current unreleased `master`
  commit for staging and development. Domainless edge installs publish the
  application on port 8000 by default.

## [1.19.1](https://github.com/yukazakiri/koakademy/compare/v1.19.0...v1.19.1) (2026-08-19)


### Bug Fixes

* **delivery:** drop removed install.ps1 from stable release assets ([f9fbabf](https://github.com/yukazakiri/koakademy/commit/f9fbabf9f950861ed0ffb387bd16a03ae3ccb494))

## [1.19.0](https://github.com/yukazakiri/koakademy/compare/v1.18.0...v1.19.0) (2026-08-19)


### Features

* **deployment:** add release-backed Swarm installer ([#155](https://github.com/yukazakiri/koakademy/issues/155)) ([8a80b9e](https://github.com/yukazakiri/koakademy/commit/8a80b9ec9cec1b8908b7fbf81b9ef2802156f148))
* **finance:** add configurable payment workspaces ([#161](https://github.com/yukazakiri/koakademy/issues/161)) ([127d2ff](https://github.com/yukazakiri/koakademy/commit/127d2ff0b26d85b2eec20195b740db899e91a144))
* **finance:** add configurable payment workspaces ([#162](https://github.com/yukazakiri/koakademy/issues/162)) ([27a8ffa](https://github.com/yukazakiri/koakademy/commit/27a8ffa3b9cd580427095eb1ae29e062cf6951d2))
* **finance:** add configurable tuition adjustment workspace ([#172](https://github.com/yukazakiri/koakademy/issues/172)) ([2ccba4e](https://github.com/yukazakiri/koakademy/commit/2ccba4ebfcbe4da0cc9214b50e400656d44d087a))
* **registrar:** add shadcn Recharts visualizations and more detailed analytics ([#180](https://github.com/yukazakiri/koakademy/issues/180)) ([6d4c9fc](https://github.com/yukazakiri/koakademy/commit/6d4c9fcb7b834d0f6db93891f1d0bbca3343f3c7))
* **registrar:** cross-tab gender breakdown by course and year level in excel export ([#184](https://github.com/yukazakiri/koakademy/issues/184)) ([f2f376f](https://github.com/yukazakiri/koakademy/commit/f2f376f899ca1418daf5908e9e6035827aa17a9b))
* **registrar:** detailed per-record breakdown in analytics excel export ([#183](https://github.com/yukazakiri/koakademy/issues/183)) ([a198148](https://github.com/yukazakiri/koakademy/commit/a19814870cc4a5adc06ce02fcd994da3a17f3212))
* **registrar:** expand and redesign registrar analytics with excel export ([#179](https://github.com/yukazakiri/koakademy/issues/179)) ([7f375c5](https://github.com/yukazakiri/koakademy/commit/7f375c5e5151abdccc47f4d96093846d4f0bd5eb))
* **registrar:** redesign admin operations ([#175](https://github.com/yukazakiri/koakademy/issues/175)) ([67e2534](https://github.com/yukazakiri/koakademy/commit/67e253460a82e475d2af0907bb8243cac647838b))
* **settings:** redesign system settings workspace ([#157](https://github.com/yukazakiri/koakademy/issues/157)) ([171b8e4](https://github.com/yukazakiri/koakademy/commit/171b8e4bdaafdf3c1a8e3363b64f758f53696040))
* **setup:** revamp setup wizard with CHED, DepEd, and TESDA-aligned curriculum ([#171](https://github.com/yukazakiri/koakademy/issues/171)) ([f2bc882](https://github.com/yukazakiri/koakademy/commit/f2bc882456c5fa4b56f70a7509da75a5b151022f))
* **students:** allow admins to adjust tuition fees with notifications ([#169](https://github.com/yukazakiri/koakademy/issues/169)) ([f93b906](https://github.com/yukazakiri/koakademy/commit/f93b906842a91622d2aa559ae9c6aae3169ac136))


### Bug Fixes

* **auth:** honor system admin tuition access ([#173](https://github.com/yukazakiri/koakademy/issues/173)) ([47b3976](https://github.com/yukazakiri/koakademy/commit/47b39769f2db619ac78e2c82de0043fb926613c8))
* **classes:** wire client-side table pagination ([#167](https://github.com/yukazakiri/koakademy/issues/167)) ([5de4a8a](https://github.com/yukazakiri/koakademy/commit/5de4a8ae2657397d9d3c2a735894819287640ad7))
* **delivery:** restore rolling image publication ([061fcc2](https://github.com/yukazakiri/koakademy/commit/061fcc27dca9549eeb52061a6436d54b63bf1861))
* **docker:** load Composer autoloader before S3 adapter check ([b79098e](https://github.com/yukazakiri/koakademy/commit/b79098e1c99ebf0dead5e49fbad2d9a618f624e5))
* **finance:** normalize tuition student search ([#174](https://github.com/yukazakiri/koakademy/issues/174)) ([12efd08](https://github.com/yukazakiri/koakademy/commit/12efd08300c33d4b7c49116bdfa2c8c5120a5fe0))
* improve fresh-install developer setup ([#185](https://github.com/yukazakiri/koakademy/issues/185)) ([6b68b51](https://github.com/yukazakiri/koakademy/commit/6b68b511aca8b764d387686384678c1e10d50f34))
* make class years curriculum-aware and unblock finance migration ([#164](https://github.com/yukazakiri/koakademy/issues/164)) ([60b57aa](https://github.com/yukazakiri/koakademy/commit/60b57aa157311010334665d7183145e2796c1e23))
* **registrar:** cast created_at to TEXT for PostgreSQL SUBSTR compatibility ([#182](https://github.com/yukazakiri/koakademy/issues/182)) ([252c8b6](https://github.com/yukazakiri/koakademy/commit/252c8b6e198ee6d8ec9d871824ec5c4835d8080d))
* **release:** gitHub release changelog timeline ([#160](https://github.com/yukazakiri/koakademy/issues/160)) ([db6f445](https://github.com/yukazakiri/koakademy/commit/db6f44563ae5b982b1e84dbfa9b23b123a0553ca))
* sectioned program schedule PDF formatting ([#165](https://github.com/yukazakiri/koakademy/issues/165)) ([6f24145](https://github.com/yukazakiri/koakademy/commit/6f24145f83b7102bcbb767fb255e93e651e8d385))
* **storage:** require S3 adapter in runtime images ([#170](https://github.com/yukazakiri/koakademy/issues/170)) ([6324079](https://github.com/yukazakiri/koakademy/commit/632407958f8c62a293169db209e70fdf59a46759))
* **telescope:** prune stale entries daily ([#177](https://github.com/yukazakiri/koakademy/issues/177)) ([995734f](https://github.com/yukazakiri/koakademy/commit/995734fa9cd224ce30b3aae50fe5f3b0ef56b789))


### Build System

* **deps:** bump actions/attest from 4.2.1 to 4.2.2 in the github-actions group ([#158](https://github.com/yukazakiri/koakademy/issues/158)) ([2550dca](https://github.com/yukazakiri/koakademy/commit/2550dca3d640c5bf45344430663903822ab68e01))
* **deps:** bump dunglas/frankenphp from `4b0713d` to `ee14233` in /docker in the docker-base-images group ([#176](https://github.com/yukazakiri/koakademy/issues/176)) ([163f132](https://github.com/yukazakiri/koakademy/commit/163f132d9f453904e5590a3d62a3545d4073f999))
* **deps:** bump the docker-base-images group in /docker with 2 updates ([#159](https://github.com/yukazakiri/koakademy/issues/159)) ([4bfaf6d](https://github.com/yukazakiri/koakademy/commit/4bfaf6d94e55adbee7d67cdd716425acaec5f9c5))
* **deps:** remove unused composer dependencies ([#168](https://github.com/yukazakiri/koakademy/issues/168)) ([96fd55a](https://github.com/yukazakiri/koakademy/commit/96fd55ac7ae341775240047ea381cfb1227c94fa))
* **docker:** install horizon at image build instead of a project dep ([#166](https://github.com/yukazakiri/koakademy/issues/166)) ([3551dcd](https://github.com/yukazakiri/koakademy/commit/3551dcd81754ccc6010b970965ac7270f1c9bc16))


### Documentation

* **docs:** remove generated helpers, local configs, and stale root docs ([#178](https://github.com/yukazakiri/koakademy/issues/178)) ([ae4ce6d](https://github.com/yukazakiri/koakademy/commit/ae4ce6df553c9e8b0cb515981ff7831fb7852daa))


### Tests

* add printable program schedule PDF export ([#163](https://github.com/yukazakiri/koakademy/issues/163)) ([b2523c5](https://github.com/yukazakiri/koakademy/commit/b2523c5e4b33d99f83cee1e87db2118927cab106))

## [1.18.0](https://github.com/yukazakiri/koakademy/compare/v1.17.0...v1.18.0) (2026-08-08)


### Features

* **delivery:** publish a FrankenPHP Octane image variant ([#149](https://github.com/yukazakiri/koakademy/issues/149)) ([e07c411](https://github.com/yukazakiri/koakademy/commit/e07c411bca4f2a78372159a93ebf374675bdd482))
* **newsletter:** add configurable marketing providers ([#143](https://github.com/yukazakiri/koakademy/issues/143)) ([2ff1241](https://github.com/yukazakiri/koakademy/commit/2ff12416ac9ab01b27b2716857babecb8422086f))
* **newsletter:** Sequenzy subscription prompt for students and faculty ([#140](https://github.com/yukazakiri/koakademy/issues/140)) ([3c97f18](https://github.com/yukazakiri/koakademy/commit/3c97f18126031721211c5149aacf6417c48f3eb5))
* **newsletter:** surface configuration in administrator settings ([#144](https://github.com/yukazakiri/koakademy/issues/144)) ([23eb1bf](https://github.com/yukazakiri/koakademy/commit/23eb1bf01bfac46e5eb55f095371abf1bb6536c7))


### Bug Fixes

* **delivery:** construct image refs locally ([#153](https://github.com/yukazakiri/koakademy/issues/153)) ([fd0a45a](https://github.com/yukazakiri/koakademy/commit/fd0a45adffca8cb74bd8d21bc41c31f57c483f79))
* **delivery:** construct image refs locally instead of passing through job outputs ([#152](https://github.com/yukazakiri/koakademy/issues/152)) ([db5f6a1](https://github.com/yukazakiri/koakademy/commit/db5f6a147a0230eb1e7bf9a89c66fb2119946ac9))
* **delivery:** separate frankenphp aliases ([1c4ba63](https://github.com/yukazakiri/koakademy/commit/1c4ba63ec65aecb91e1b81ac501dba384f0286bc))
* **deps:** update frontend packages and regenerate lockfile ([cea0549](https://github.com/yukazakiri/koakademy/commit/cea0549eb6af1b330373d520f5cc0ac32bce9d39))
* **docker:** remove COPY of deleted patches directory ([130eccf](https://github.com/yukazakiri/koakademy/commit/130eccf60726195ce0090ac509cb6b20463bbbc0))
* **inertia:** parse initial page payload ([#154](https://github.com/yukazakiri/koakademy/issues/154)) ([a89236e](https://github.com/yukazakiri/koakademy/commit/a89236e377743e2f06258e9cf2c0fd7112f1eb11))
* **newsletter:** expose administrator settings route ([#145](https://github.com/yukazakiri/koakademy/issues/145)) ([95fbbe0](https://github.com/yukazakiri/koakademy/commit/95fbbe0794a8de4a872ad9688e84fe9c34ea3e71))
* **newsletter:** keep student consent prompt available ([#146](https://github.com/yukazakiri/koakademy/issues/146)) ([ac93761](https://github.com/yukazakiri/koakademy/commit/ac93761606f78751f5b285fe60d3fdca44866ca7))


### Performance Improvements

* **docker:** native parallel builds and slimmer container images ([#151](https://github.com/yukazakiri/koakademy/issues/151)) ([2eb00a2](https://github.com/yukazakiri/koakademy/commit/2eb00a28e6ddd6ea72b1a3cbf3477f3a1ac195b7))
* **docker:** trim PHP extensions and fix container boot ([#150](https://github.com/yukazakiri/koakademy/issues/150)) ([79f7761](https://github.com/yukazakiri/koakademy/commit/79f7761f5227d6521ebf2d4690de39cc2aa205d2))


### Build System

* **deps:** bump the docker-base-images group in /docker with 2 updates ([#142](https://github.com/yukazakiri/koakademy/issues/142)) ([4e22755](https://github.com/yukazakiri/koakademy/commit/4e22755e9712d8f3e705184e5b095ee46e081c5b))
* **deps:** bump the github-actions group with 2 updates ([#141](https://github.com/yukazakiri/koakademy/issues/141)) ([b047c2d](https://github.com/yukazakiri/koakademy/commit/b047c2d1fcee070d2cab98f39a214ed13cd0cffa))


### Documentation

* **readme:** add notes from the author ([c2f307d](https://github.com/yukazakiri/koakademy/commit/c2f307d1e85e76b3798a45c1093a36dfa7c60b59))
* **readme:** add notes from the author ([#148](https://github.com/yukazakiri/koakademy/issues/148)) ([e9a02dd](https://github.com/yukazakiri/koakademy/commit/e9a02dd4548cfa9bc3d35f5214962ff246bbe337))
* **readme:** center self-hosted story ([8d63bfd](https://github.com/yukazakiri/koakademy/commit/8d63bfd8c9c53842e28748fe2037a278af201bab))


### Code Refactoring

* **branding:** rebrand DCCP to KoAkademy ([d2f5723](https://github.com/yukazakiri/koakademy/commit/d2f57237c704a5e840f5663b73ccd41dd641899c))
* **queues:** replace Station with Horizon and self-host Pennant Manager ([#147](https://github.com/yukazakiri/koakademy/issues/147)) ([ff087d0](https://github.com/yukazakiri/koakademy/commit/ff087d05dc602ff4a5098974b98e5557f93b6c17))


### Tests

* add newsletter subscription prompt for students and faculty ([#138](https://github.com/yukazakiri/koakademy/issues/138)) ([c3bac3f](https://github.com/yukazakiri/koakademy/commit/c3bac3ffb7b1a261f7787b78cfc5c6095fbf3a1a))

## [1.17.0](https://github.com/yukazakiri/koakademy/compare/v1.16.2...v1.17.0) (2026-08-01)


### Features

* **enrollments:** add resilient realtime assessment exports ([#134](https://github.com/yukazakiri/koakademy/issues/134)) ([3e29818](https://github.com/yukazakiri/koakademy/commit/3e29818786f52ac0b97247534e7f5f1465c52a20))
* **installer:** add repair/heal path for existing deployments ([f4b432f](https://github.com/yukazakiri/koakademy/commit/f4b432f2259b84a30f140030dac812745be81ff0))
* **library:** add filters, pagination, and bulk delete to admin book… ([#129](https://github.com/yukazakiri/koakademy/issues/129)) ([ba83d25](https://github.com/yukazakiri/koakademy/commit/ba83d2545d703a7ef3913bc7b1121d6972b85463))


### Bug Fixes

* **enrollments:** support legacy export IDs and Pusher cluster ([#137](https://github.com/yukazakiri/koakademy/issues/137)) ([89e7c51](https://github.com/yukazakiri/koakademy/commit/89e7c51f3dd22cb79f0680f9e3370471674db0ac))
* **enrollments:** use postgres-safe export locking ([#136](https://github.com/yukazakiri/koakademy/issues/136)) ([55cabf7](https://github.com/yukazakiri/koakademy/commit/55cabf74ec0213af79e7d28913c2e79f5c5dd08d))


### Maintenance

* remove unused files and dev artifacts ([c17229a](https://github.com/yukazakiri/koakademy/commit/c17229a424ddffa4eaa5fbbcb083aacc97343267))

## [1.16.2](https://github.com/yukazakiri/koakademy/compare/v1.16.1...v1.16.2) (2026-07-29)


### Bug Fixes

* **delivery:** publish edge and allow manual releases ([#127](https://github.com/yukazakiri/koakademy/issues/127)) ([88fc7b2](https://github.com/yukazakiri/koakademy/commit/88fc7b2922c3a5ec27a23dbdb5576f2469f6da37))


### Continuous Integration

* **actions:** streamline validation and edge delivery ([#126](https://github.com/yukazakiri/koakademy/issues/126)) ([1b12efb](https://github.com/yukazakiri/koakademy/commit/1b12efb9f937311500f45463194b42145024a5d1))

## [1.16.1](https://github.com/yukazakiri/koakademy/compare/v1.16.0...v1.16.1) (2026-07-29)


### Bug Fixes

* **enrollments:** restore analytics loading icon import ([#124](https://github.com/yukazakiri/koakademy/issues/124)) ([fb673a5](https://github.com/yukazakiri/koakademy/commit/fb673a54cfad134c418efc381dc1126efc8acebd))

## [1.16.0](https://github.com/yukazakiri/koakademy/compare/v1.15.1...v1.16.0) (2026-07-29)


### Features

* **enrollments:** add course filter and reliable assessment exports ([#122](https://github.com/yukazakiri/koakademy/issues/122)) ([2e6b63c](https://github.com/yukazakiri/koakademy/commit/2e6b63c1286e8ad385bfaf6ce3cf293cd5461173))

## [1.15.1](https://github.com/yukazakiri/koakademy/compare/v1.15.0...v1.15.1) (2026-07-29)


### Bug Fixes

* **enrollment:** repair cashier ledger schema ([#120](https://github.com/yukazakiri/koakademy/issues/120)) ([1313072](https://github.com/yukazakiri/koakademy/commit/1313072cb68dd68e285cea1e079d1df085eea865))

## [1.15.0](https://github.com/yukazakiri/koakademy/compare/v1.14.0...v1.15.0) (2026-07-29)


### Features

* **finance:** deliver official student eReceipts and eInvoices ([#118](https://github.com/yukazakiri/koakademy/issues/118)) ([f16a540](https://github.com/yukazakiri/koakademy/commit/f16a5408003a92e2120367e264df91c5a9f38149))

## [1.14.0](https://github.com/yukazakiri/koakademy/compare/v1.13.1...v1.14.0) (2026-07-29)


### Features

* **notifications:** add personal notification inbox ([#116](https://github.com/yukazakiri/koakademy/issues/116)) ([1aac6a3](https://github.com/yukazakiri/koakademy/commit/1aac6a3290a6c15c6bf4818f9a53f06f79bcc969))

## [1.13.1](https://github.com/yukazakiri/koakademy/compare/v1.13.0...v1.13.1) (2026-07-29)


### Bug Fixes

* **finance:** restore receive payment student search ([#114](https://github.com/yukazakiri/koakademy/issues/114)) ([755f55c](https://github.com/yukazakiri/koakademy/commit/755f55c8d76fc9b630a581d6d0dd3bbb0c0aa2bd))

## [1.13.0](https://github.com/yukazakiri/koakademy/compare/v1.12.1...v1.13.0) (2026-07-29)


### Features

* **enrollment:** make enrollment workflows policy-driven ([#111](https://github.com/yukazakiri/koakademy/issues/111)) ([84a742c](https://github.com/yukazakiri/koakademy/commit/84a742cd9b26ef17c70ec175559e15016e05e268))

## [1.12.1](https://github.com/yukazakiri/koakademy/compare/v1.12.0...v1.12.1) (2026-07-27)


### Bug Fixes

* **release:** allow recovery publication ([ee250e6](https://github.com/yukazakiri/koakademy/commit/ee250e6ddb964eb69252edb53e26bc09a39a5232))
* **release:** tolerate cache export failures ([aef0679](https://github.com/yukazakiri/koakademy/commit/aef067959867558f834b4a1fda9a7f18127787f2))


### Miscellaneous Chores

* added Agent Skills ([7cd8041](https://github.com/yukazakiri/koakademy/commit/7cd804157095576c66569626e535bd76bb51d02e))
* Codex/fix release version contract ([#109](https://github.com/yukazakiri/koakademy/issues/109)) ([2f9f0f9](https://github.com/yukazakiri/koakademy/commit/2f9f0f903a832820809f25b276acf7f54f28647a))
* refactored by rector ([1a082e2](https://github.com/yukazakiri/koakademy/commit/1a082e2eab4bbc08d89493ebed3531451dcf176d))
* update readme ([42e3f6a](https://github.com/yukazakiri/koakademy/commit/42e3f6af8137f8ffe89d0abaa3b67555b7297687))

## [1.12.0](https://github.com/yukazakiri/koakademy/compare/v1.11.0...v1.12.0) (2026-07-27)


### Features

* **enrollments:** add fee overrides and discount presets ([62e7296](https://github.com/yukazakiri/koakademy/commit/62e72963c95d35319d8eb0e582007426e271337e))


### Miscellaneous Chores

* update version to 1.11.0 [skip ci] ([1d92c4c](https://github.com/yukazakiri/koakademy/commit/1d92c4c9a639676c9c02600c0bc18a51e502c1b2))
* update version to 1.11.0-dev.1.0 [skip ci] ([34d5f7e](https://github.com/yukazakiri/koakademy/commit/34d5f7eb00b060dc0b00f9ced67a27cf34cfbf9f))

## Changelog

Notable project changes are recorded here. KoAkademy follows semantic versioning for stable releases where practical; because the project is beta, documented APIs and operational contracts can still change between releases and will be called out.

## Unreleased

### Added

- Release-backed installer asset contract checks and fixture coverage for the
  complete Linux Swarm release bundle
- One-line Bash installer for a default Docker Swarm deployment
- Runtime stable-tag discovery for KoAkademy and optional local RustFS
- Docker-secret-backed PostgreSQL, Redis, object storage, migration jobs, and first-run health verification
- Supported production Compose topology with KoAkademy, PostgreSQL, Redis, and Gotenberg
- Canonical self-hosting, deployment, configuration, troubleshooting, architecture, FAQ, security, and contribution documentation
- Deterministic root-Markdown-to-MDX synchronization with CI drift checks
- Secret-free CI covering PHP formatting, Pest, frontend and Astro builds, docs checks, Compose validation, and shell syntax
- Production contract tests for host validation, safe environment values, service exposure, setup onboarding, PDF rendering, metadata, and API documentation
- Release Please configuration and contract tests for reviewed stable release pull requests
- AMD64 and ARM64 container build validation, SBOM/provenance generation, and GitHub attestations

### Changed

- Stable installer releases now publish and checksum the operator command and
  its Swarm runtime assets alongside the bootstrap
- Self-hosting now defaults to manager-pinned Swarm services with host ports for KoAkademy and optional RustFS; Compose remains the manual path
- GitHub Pages deployment is paused while the repository is private
- Production onboarding now uses the real `/setup` wizard
- Production migrations are an explicit operator action and are disabled on container startup by default
- Trusted hosts derive from configured application/portal/admin hosts, with optional additional exact hosts
- Production uploads require S3-compatible storage, either external or the optional local RustFS service
- `spatie/laravel-pdf` uses Gotenberg without an unavailable DOMPDF fallback
- Updated the locked Guzzle, passkey, and WebAuthn dependency chain to clear known security advisories
- Package and container metadata consistently identify KoAkademy and AGPL-3.0-or-later
- Public API documentation is limited to the tested settings and student-verification subset
- Delivery now publishes immutable SHA images to GHCR and Docker Hub before promoting `edge` or stable aliases
- Stable GitHub Releases remain draft until containers, manifests, attestations, assets, and checksums succeed
- Production Docker builds use Node.js 22 with `npm ci` and select a checksummed Supercronic binary by target architecture
- Pull requests use Conventional Commit titles as the squash-merge and release-version input

### Removed

- Devcontainer instructions for a `.devcontainer/` implementation that does not exist
- Fictional student CRUD API documentation
- Project-specific credentials and unsafe development values from the production environment example
- Commit-per-prerelease automation, mutable `dev-latest` updates, and bot-authored build-metadata commits

## Released versions

Release-specific notes before this changelog was introduced remain available on [GitHub Releases](https://github.com/yukazakiri/koakademy/releases). They are not reconstructed here because doing so would invent historical detail.
