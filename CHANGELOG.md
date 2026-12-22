# Changelog

## [1.10.0](https://github.com/WebFiori/ai/compare/v1.9.0...v1.10.0) (2026-12-22)


### Features

* a soft time budget for a run, and the CI on PHP 8.6 ([5550798](https://github.com/WebFiori/ai/commit/555079810580830d5a39d3435695ca935bc10907))
* **run:** a soft time budget for a run ([315f444](https://github.com/WebFiori/ai/commit/315f444fc466afbb65934720b91ede646d546976))
* **run:** add the time budget options and the deadline of a run ([196b312](https://github.com/WebFiori/ai/commit/196b312734a9d7fa6c01f3d916e02694f0f11baf))
* **run:** carry the time a run worked across a pause ([eac4d13](https://github.com/WebFiori/ai/commit/eac4d1398d3181cb9ea68354066dde95c5bbfd7a))
* **run:** report nested agents that the time budget skips or cuts short ([63224da](https://github.com/WebFiori/ai/commit/63224da16d24093c602818f289e9e193a38e0e78))
* **run:** stop a run softly when its time budget is spent ([5fcbd69](https://github.com/WebFiori/ai/commit/5fcbd696d682622ea233b7d00c31b29d4bb8b056))
* **run:** stop a streaming run softly when its time budget is spent ([6baea38](https://github.com/WebFiori/ai/commit/6baea38e2d1da6e90a1b5eab536247f855521a9f))

## [1.9.0](https://github.com/WebFiori/ai/compare/v1.8.0...v1.9.0) (2026-12-17)


### Features

* **agents:** let AgentTool choose its tools per run and wrap each run with hooks ([471a518](https://github.com/WebFiori/ai/commit/471a518815f1e34c676f6f9e48df3fd7953cc936))
* **agents:** limit nesting depth and agent calls of one request ([0d17f05](https://github.com/WebFiori/ai/commit/0d17f05e5edd1598cd6d4c98a1f98dfbfe59fb12))
* **agents:** multi-agent runs with RunContext: nested usage and cost, tagged events, limits and final answers ([11fe7d8](https://github.com/WebFiori/ai/commit/11fe7d831eb3c9a99fe58b81e00dba6554f60363))
* **agents:** report agent runs that failed with the usage they already spent ([d089952](https://github.com/WebFiori/ai/commit/d0899528674d1a6739e3c4d61886155326c761c9))
* **agents:** report nested agent runs to the top-level run ([0493d18](https://github.com/WebFiori/ai/commit/0493d18cfdcc928debcee9aead97a87520952d68))
* **agents:** report the cost of nested agent runs and the total cost ([324c2f9](https://github.com/WebFiori/ai/commit/324c2f9f1fe737e5abcc38c0d6b8f1bc720078b1))
* **config:** let the client config drop chat options for its model ([e6d1ae4](https://github.com/WebFiori/ai/commit/e6d1ae4aa2d8977d2af9f9590856af2e807694d3))
* multi-agent runs, refused parameters, and suspend and resume of the tool loop ([63b88bb](https://github.com/WebFiori/ai/commit/63b88bbda30090501f141147c01fbb494b509791))
* **provider:** handle parameters a model refuses, and report HTTP errors in streams ([647240b](https://github.com/WebFiori/ai/commit/647240bc13e77e242cf7e9e8f1b02756e9a68171))
* **provider:** optionally retry once without a refused sampling hint ([833837d](https://github.com/WebFiori/ai/commit/833837d34d2a4e477a4cb5052e15f8defc28018e))
* **provider:** throw UnsupportedParameterException when a model refuses a parameter ([00456ff](https://github.com/WebFiori/ai/commit/00456ffed63954b08c12ab6a75622f8f21868788))
* **run:** add RunContext and RunAwareToolInterface for per-run state in tool loops ([8f99246](https://github.com/WebFiori/ai/commit/8f99246b8ded028c9f61611dac697e3cd6fcb131))
* **status:** tag status events with their run and forward nested runs ([a6e8d91](https://github.com/WebFiori/ai/commit/a6e8d91d9dbf2ffe65059a27b242dc5d292d5c75))
* **tools:** fail a question asked inside a nested agent run ([9914d88](https://github.com/WebFiori/ai/commit/9914d88cb37e3fabdcb61e3d017d4a6066bebcd3))
* **tools:** let a tool end the tool loop with its result as the final answer ([7ea2fbb](https://github.com/WebFiori/ai/commit/7ea2fbb50309640fd1b552872d863a7c96cff070))
* **tools:** let a tool pause the tool loop to ask the user a question ([a82ea87](https://github.com/WebFiori/ai/commit/a82ea87607a5c3478dbc9dde2cc2f4bfadf0b2bc))
* **tools:** pause and resume the streaming tool loop ([9dfbe9a](https://github.com/WebFiori/ai/commit/9dfbe9a66e6f2542fbe5d3a034662328d41f45ff))
* **tools:** resume a paused tool loop with the user's answers ([178d364](https://github.com/WebFiori/ai/commit/178d364f3c6ad439d43dbe48c2f58606759e8460))
* **tools:** sign a stored paused run and limit its age ([3f3fdd6](https://github.com/WebFiori/ai/commit/3f3fdd615096d9d6475e115c98dc283e6a3a563b))
* **tools:** suspend and resume the tool loop for user input ([580b112](https://github.com/WebFiori/ai/commit/580b112c83a971341ec5c9cf1139fee09f1ef58e))


### Bug Fixes

* **anthropic:** send a tool call without arguments as an empty object ([0e55b1a](https://github.com/WebFiori/ai/commit/0e55b1a0016d8d85cb348de771b798c3e784c322))
* **anthropic:** send a tool call without arguments as an empty object ([b109fcd](https://github.com/WebFiori/ai/commit/b109fcd79b6bd0bffd52c66247062e640bfd5e2a)), refs [#226](https://github.com/WebFiori/ai/issues/226)
* **provider:** report Claude's stop_sequences as the stop option in a refusal ([cb1b074](https://github.com/WebFiori/ai/commit/cb1b074214de7bc98ae07675dceb692a901674f9)), refs [#209](https://github.com/WebFiori/ai/issues/209)
* **streaming:** report an HTTP error response to a streaming request ([8503188](https://github.com/WebFiori/ai/commit/85031884d0f69d3f21cb6e8b6c71667bf4c3fbd4)), refs [#231](https://github.com/WebFiori/ai/issues/231)
* **usage:** sum usage over all requests of an auto-executed tool loop ([5e50bd8](https://github.com/WebFiori/ai/commit/5e50bd88becee1a4a7fec0de28bcc414ec6f3da2))
* **usage:** sum usage over all requests of an auto-executed tool loop ([2af1cad](https://github.com/WebFiori/ai/commit/2af1cad2bc6379c3f0926753a713e9ad3b52f3b3)), refs [#216](https://github.com/WebFiori/ai/issues/216)

## [1.8.0](https://github.com/WebFiori/ai/compare/v1.7.0...v1.8.0) (2026-11-17)


### Features

* **anthropic:** report cache read/write tokens and include them in prompt tokens ([3a69dba](https://github.com/WebFiori/ai/commit/3a69dba207fdc6fe3a65e1d83830ac5efeaaf219)), closes [#200](https://github.com/WebFiori/ai/issues/200)
* **bedrock:** report cache read/write tokens and include them in prompt tokens ([40c4410](https://github.com/WebFiori/ai/commit/40c4410040f1a6966dc54cc8e4349705e6265e1a)), closes [#201](https://github.com/WebFiori/ai/issues/201)
* **google:** report cached tokens from generateContent and Interactions API ([16b9372](https://github.com/WebFiori/ai/commit/16b9372bd7b9904a1a7057f7bd91518aa1527129)), closes [#198](https://github.com/WebFiori/ai/issues/198)
* **openai:** report cached tokens from prompt_tokens_details ([f43bdb0](https://github.com/WebFiori/ai/commit/f43bdb0239e454346dffebc2160dbae18bf0ba78)), closes [#199](https://github.com/WebFiori/ai/issues/199)
* **usage:** add cached and cache-write input tokens to Usage and price them in cost calculation ([71da5b9](https://github.com/WebFiori/ai/commit/71da5b94b8e919d890e8c05a4ec29862a8a76d22)), closes [#197](https://github.com/WebFiori/ai/issues/197)
* **usage:** report and price cached input tokens across providers ([45dbfc5](https://github.com/WebFiori/ai/commit/45dbfc5cd1bd92f93d75a5259b59db917670ba44))
* **usage:** report cached tokens in chat audit entries and metrics ([f3d758d](https://github.com/WebFiori/ai/commit/f3d758d2c8c81a5bdae20be3cd8efdf3e286ad7c))


### Bug Fixes

* **cache:** include tool definitions and response-format options in the chat cache key ([0273a30](https://github.com/WebFiori/ai/commit/0273a30da7b665ed10b91b282af6402a8f3a3be6))
* **cache:** include tool definitions and response-format options in the chat cache key ([d495755](https://github.com/WebFiori/ai/commit/d495755bfb9b574b3737717dbc0fad2a8512155c)), closes [#204](https://github.com/WebFiori/ai/issues/204)
* **google:** keep the cancellation token on incrementally built requests ([a3f0b27](https://github.com/WebFiori/ai/commit/a3f0b27a8cf946bc05e0c5cc73feae141c5b3d10))
* **tools:** rebuild the request after mid-loop truncation instead of appending to it ([c72fa0c](https://github.com/WebFiori/ai/commit/c72fa0c4c9577b8fe4802f4a28ab9835651cbc42))
* **tools:** rebuild the request after mid-loop truncation instead of appending to it ([89b57fa](https://github.com/WebFiori/ai/commit/89b57faea10bd2d41e81b55698ae5e099df55448)), closes [#206](https://github.com/WebFiori/ai/issues/206)

## [1.7.0](https://github.com/WebFiori/ai/compare/v1.6.0...v1.7.0) (2026-11-08)


### Features

* **streaming:** auto-execute tool loop for streamChat() (ADR-0060) ([#193](https://github.com/WebFiori/ai/issues/193)) ([a1c59d4](https://github.com/WebFiori/ai/commit/a1c59d4734ad4eed52fb51946f4279a5eb9dd591))
* **tools:** final synthesis pass when the tool loop hits its iteration cap ([#191](https://github.com/WebFiori/ai/issues/191)) ([7c502b8](https://github.com/WebFiori/ai/commit/7c502b8de5c588d6aa6cb25673decf3804b714cc))


### Bug Fixes

* **google:** Interactions API streaming surfaces tool calls (gemini-3.x) ([#195](https://github.com/WebFiori/ai/issues/195)) ([00b7fe3](https://github.com/WebFiori/ai/commit/00b7fe37404c821e39dacd5873d32b1d277a31ec))

## [1.6.0](https://github.com/WebFiori/ai/compare/v1.5.0...v1.6.0) (2026-11-04)


### Features

* request cancellation — external stop signal, propagation, curl_multi transport ([#187](https://github.com/WebFiori/ai/issues/187)) ([7428922](https://github.com/WebFiori/ai/commit/74289220f2865985f2e23bfc650b1fb951ba3768))

## [1.5.0](https://github.com/WebFiori/ai/compare/v1.4.0...v1.5.0) (2026-10-26)


### Features

* v1.5.0 Request Cancellation (CancellationToken) [epic [#176](https://github.com/WebFiori/ai/issues/176)] ([#183](https://github.com/WebFiori/ai/issues/183)) ([d9a4757](https://github.com/WebFiori/ai/commit/d9a4757605a646a74ff3292919e215a211b7dd1c))

## [1.4.0](https://github.com/WebFiori/ai/compare/v1.3.1...v1.4.0) (2026-10-19)


### Features

* **context:** re-apply context window strategy between tool iterations ([#173](https://github.com/WebFiori/ai/issues/173)) ([0e229a7](https://github.com/WebFiori/ai/commit/0e229a7138c07851f255996228c3ba3686ae5fd2))

## [1.3.1](https://github.com/WebFiori/ai/compare/v1.3.0...v1.3.1) (2026-09-29)


### Bug Fixes

* **google:** serialize empty schema properties as {} not [] ([#170](https://github.com/WebFiori/ai/issues/170)) ([931036c](https://github.com/WebFiori/ai/commit/931036cf7fae2a8781a51dc2b339c522d4176932)), closes [#169](https://github.com/WebFiori/ai/issues/169)

## [1.3.0](https://github.com/WebFiori/ai/compare/v1.2.0...v1.3.0) (2026-09-28)


### Features

* **redaction:** expose active rules and offset-based detect() ([c7db6bc](https://github.com/WebFiori/ai/commit/c7db6bc547b9f2e42cddffc3bbc9dc61fb33355d))
* **redaction:** expose active rules and offset-based detect() ([58e48be](https://github.com/WebFiori/ai/commit/58e48be4c75159aa6ded3aadec18777d9076609b)), closes [#165](https://github.com/WebFiori/ai/issues/165)
* **tools:** per-tool success/failure status events + guarded execute() ([a71b63c](https://github.com/WebFiori/ai/commit/a71b63cf443e4877f95fdea12de210a1e6a8721c))
* **tools:** report per-tool success/failure in status events; guard tool execute() ([8f44846](https://github.com/WebFiori/ai/commit/8f4484607766b04e910d69d13ebe93375d75af58)), closes [#164](https://github.com/WebFiori/ai/issues/164)

## [1.2.0](https://github.com/WebFiori/ai/compare/v1.1.0...v1.2.0) (2026-09-20)


### Features

* **agents:** add domain boundary guardrails to AgentProfile ([f9117b3](https://github.com/WebFiori/ai/commit/f9117b3e5808fb3d9de2e3e511fc7b37449e167b))
* **agents:** add domain boundary guardrails to AgentProfile ([392feba](https://github.com/WebFiori/ai/commit/392feba5db9c62d94f92c6365c56b9bd47eb41db)), closes [#160](https://github.com/WebFiori/ai/issues/160)
* **cache:** add toArray/fromArray serialization to ChatResponse object graph ([46ab66f](https://github.com/WebFiori/ai/commit/46ab66f4d45c1a512bcb89ce6888d85b803489d5))
* **cache:** add toArray/fromArray serialization to ChatResponse object graph ([1e49704](https://github.com/WebFiori/ai/commit/1e497043e3b5dea410ecafe27f8af6bd96fbc3bc)), closes [#143](https://github.com/WebFiori/ai/issues/143)

## [1.1.0](https://github.com/WebFiori/ai/compare/v1.0.0...v1.1.0) (2026-09-14)


### Features

* **AgentProfile:** accept array examples[].output as authoring sugar ([db233f9](https://github.com/WebFiori/ai/commit/db233f9f6da867019bffcd43e96b0faaa6b668c3)), closes [#157](https://github.com/WebFiori/ai/issues/157)
* **AgentProfile:** allow output_format to be string|array (parity with context) ([e65b454](https://github.com/WebFiori/ai/commit/e65b454e20eac195b9f51f02df12a0c2476f9f67)), closes [#157](https://github.com/WebFiori/ai/issues/157)


### Miscellaneous Chores

* **deps:** bump WebFiori/workflows/.github/workflows/coverage-codecov.yaml ([335eaf9](https://github.com/WebFiori/ai/commit/335eaf9a37ef6595e569a972949da66bbad506f0))
* **deps:** bump WebFiori/workflows/.github/workflows/coverage-codecov.yaml from 1.2.5 to 1.2.7 ([d41fc7a](https://github.com/WebFiori/ai/commit/d41fc7af24cedb938069eed8cd16ca1ed1b8e2a3))
* **deps:** bump WebFiori/workflows/.github/workflows/quality-sonarcloud.yaml ([eff5c2a](https://github.com/WebFiori/ai/commit/eff5c2ac0e97527a1c9ce3b745f3dfa98910ca06))
* **deps:** bump WebFiori/workflows/.github/workflows/quality-sonarcloud.yaml from 1.2.6 to 1.2.7 ([53a1c74](https://github.com/WebFiori/ai/commit/53a1c74e29ed1d2056aa3990849e81a55f7be8a6))
* **deps:** bump WebFiori/workflows/.github/workflows/test-php.yaml ([ea41ac3](https://github.com/WebFiori/ai/commit/ea41ac3d15757f6c47c6f61c9bafb12ba7068f32))
* **deps:** bump WebFiori/workflows/.github/workflows/test-php.yaml from 1.2.5 to 1.2.7 ([a47e37f](https://github.com/WebFiori/ai/commit/a47e37febe6a0b344f41c2cfa5d804a281af8ae6))
* Merge pull request [#158](https://github.com/WebFiori/ai/issues/158) from WebFiori/dev ([9b19188](https://github.com/WebFiori/ai/commit/9b19188e20b1aafb7584016ed399ba2fbfae4238))

## [1.0.0](https://github.com/WebFiori/ai/compare/v0.6.3...v1.0.0) (2026-09-02)


### ⚠ BREAKING CHANGES

* **bedrock:** remove deprecated AwsSigner/AwsCredentialChain shims
* **bedrock:** convert ApiMethod to a string-backed enum

### Features

* add WebFiori AI library expert agent profile ([7f329f7](https://github.com/WebFiori/ai/commit/7f329f73a0b18a49d62e08b0d45f1d767862907a))
* agent profile, examples fixes, RAG improvements, ADR updates ([241977a](https://github.com/WebFiori/ai/commit/241977a79dd8f0fc8782bb98648dd24f13a944c3))
* **agents:** add AgentMemory — persistent learning via RAG and feedback ([fa23cfe](https://github.com/WebFiori/ai/commit/fa23cfe89d262c0b1e3ceacf5e66e717b70f597a)), closes [#124](https://github.com/WebFiori/ai/issues/124)
* **agents:** add profile inheritance via 'extends' key in AgentProfile ([8563408](https://github.com/WebFiori/ai/commit/85634082b6507fb6d9d831d2e3331b31681d7f86)), closes [#133](https://github.com/WebFiori/ai/issues/133)
* **agents:** add profile inheritance via extends key ([fd85234](https://github.com/WebFiori/ai/commit/fd8523438b9e7ddd7bfeef7a9ffd0b1a90c382e3))
* **agents:** support array type for AgentProfile context field ([a80bd67](https://github.com/WebFiori/ai/commit/a80bd67b21b34f0517529f3ea0df05b671256f97))
* **agents:** support array type for AgentProfile context field ([1a95a84](https://github.com/WebFiori/ai/commit/1a95a84e78d7e8a657bf7d57ac42748e9f4df15e)), closes [#134](https://github.com/WebFiori/ai/issues/134)
* **context:** add ContextUsage snapshot via getContextUsage() ([e9059ef](https://github.com/WebFiori/ai/commit/e9059ef4924ea5ee048ff33ba605fb1d89043522)), closes [#137](https://github.com/WebFiori/ai/issues/137)
* **context:** add ContextWindowConfig model context-window table ([1ec797d](https://github.com/WebFiori/ai/commit/1ec797d88d4619a7086360ceddd94059e62c16be))
* **context:** add ContextWindowConfig model context-window table ([5eabc61](https://github.com/WebFiori/ai/commit/5eabc618d9663d2f8631c4c35a2dc98e956d2f5c)), closes [#138](https://github.com/WebFiori/ai/issues/138)
* **rag:** add RagProviderInterface — unified provider-agnostic RAG ([4b887a6](https://github.com/WebFiori/ai/commit/4b887a64ef3975942fe4bde142ba485e830e7650)), closes [#125](https://github.com/WebFiori/ai/issues/125)


### Bug Fixes

* **auth:** validate private key before signing JWT in GoogleAuth ([4d2b02b](https://github.com/WebFiori/ai/commit/4d2b02bdc3353cba4dedc55faa6517a4755ff3d9))
* **examples:** update all examples to current API ([3a855c9](https://github.com/WebFiori/ai/commit/3a855c92a6d025c558c9841cff829db4a4f33fab))
* **exception:** correct UnsupportedFeatureException argument order ([6a2129e](https://github.com/WebFiori/ai/commit/6a2129e00800b9ac4da6cb0167548c444f6be5ff)), closes [#37](https://github.com/WebFiori/ai/issues/37)
* **http:** remove deprecated curl_close() calls in CurlHttpClient ([3eac572](https://github.com/WebFiori/ai/commit/3eac572219cbdcd0f61620931b70965e6f612450))
* **rag:** correct GoogleRagProvider retrieveContexts API format ([ae87f67](https://github.com/WebFiori/ai/commit/ae87f67eed22760d265b605aefbba2abe20eea9f))
* **rag:** correct Retriever query-embedding cache to honor CacheInterface ([375bc51](https://github.com/WebFiori/ai/commit/375bc51c1a3d012dcf79cf054bf7ab7586f12e8b)), closes [#36](https://github.com/WebFiori/ai/issues/36)
* remove deprecated resource-free calls for PHP 8.5 ([2da2976](https://github.com/WebFiori/ai/commit/2da297663a091a90bbce651f38a8a94a0587ee38))


### Performance Improvements

* **cache:** use incremental hashing for chat cache keys ([4fc361f](https://github.com/WebFiori/ai/commit/4fc361fbeff98195546a2379b674f56be57f5762)), closes [#65](https://github.com/WebFiori/ai/issues/65)


### Miscellaneous Chores

* align release-please-config.json with webfiori/http ([87a4d84](https://github.com/WebFiori/ai/commit/87a4d8448bd9f1a840ad630d6d90eb312754ef7c))
* Merge pull request [#130](https://github.com/WebFiori/ai/issues/130) from WebFiori/dev ([e8030e1](https://github.com/WebFiori/ai/commit/e8030e19ed30d9c54221a9fa6b1e2879fab7d3db))
* Merge pull request [#131](https://github.com/WebFiori/ai/issues/131) from WebFiori/dev ([974ee10](https://github.com/WebFiori/ai/commit/974ee1013d5032b79de053a0df492cb1f75fb642))
* Merge pull request [#139](https://github.com/WebFiori/ai/issues/139) from WebFiori/dev ([8b2c6fb](https://github.com/WebFiori/ai/commit/8b2c6fb81fb7fd14dd4156595424aeec2643e817))
* Merge pull request [#140](https://github.com/WebFiori/ai/issues/140) from WebFiori/dev ([d60fe1d](https://github.com/WebFiori/ai/commit/d60fe1de60201e768604ae92974fdaad4cf189a7))
* Merge pull request [#142](https://github.com/WebFiori/ai/issues/142) from WebFiori/perf/cache-incremental-hashing ([733cc8b](https://github.com/WebFiori/ai/commit/733cc8bd605fca770698833fc85a0302df3d3a06))
* Merge pull request [#150](https://github.com/WebFiori/ai/issues/150) from WebFiori/dev ([e75735e](https://github.com/WebFiori/ai/commit/e75735e60699531cdf91aed26abcf0c2ea1e7eb3))
* Merge pull request [#151](https://github.com/WebFiori/ai/issues/151) from WebFiori/dev ([a79ceda](https://github.com/WebFiori/ai/commit/a79ceda6682a1c44fbc4f7b3d5e57a8c2ccb1723))
* re-trigger release-please after backfilling v0.6.2 release ([7b6defc](https://github.com/WebFiori/ai/commit/7b6defcc5ac3dc23803faa8bbf0f2a1508c93377))
* re-trigger release-please after marking [#127](https://github.com/WebFiori/ai/issues/127) released ([ae7ff3d](https://github.com/WebFiori/ai/commit/ae7ff3d27f7eb982dd2d79bbd513c6ec8097786b))
* re-trigger release-please after state reset ([0d19db2](https://github.com/WebFiori/ai/commit/0d19db2d455e2a3cbe605df07e8d6672771cb52d))
* remove accidentally committed .db file ([53d0b5d](https://github.com/WebFiori/ai/commit/53d0b5d185564252d1a86ba8673a4921bbe1d2d5))
* Update php85.yaml ([ca6cfad](https://github.com/WebFiori/ai/commit/ca6cfad4975eee81db1856b666fa2d369222f938))


### Code Refactoring

* **bedrock:** convert ApiMethod to a string-backed enum ([133604b](https://github.com/WebFiori/ai/commit/133604b94475054113eb84294f6624d4c6cd6f39)), closes [#37](https://github.com/WebFiori/ai/issues/37)
* **bedrock:** remove deprecated AwsSigner/AwsCredentialChain shims ([974cd45](https://github.com/WebFiori/ai/commit/974cd458d7f3923b66120905b1d5dd8d2a1bac9a)), closes [#37](https://github.com/WebFiori/ai/issues/37)

## [0.6.2](https://github.com/WebFiori/ai/compare/v0.6.0...v0.6.2) (2026-08-25)


### Features

* **context:** Add SummarizingWindowStrategy ([#121](https://github.com/WebFiori/ai/issues/121)) ([9785b4a](https://github.com/WebFiori/ai/commit/9785b4a0d5b8a5fafa4a0b8584305a213928e75a))
* **core:** add dynamic temperature strategy ([dadb4c3](https://github.com/WebFiori/ai/commit/dadb4c310a517a21da6ca68607718f5ff89eeabe)), closes [#122](https://github.com/WebFiori/ai/issues/122)


### Bug Fixes

* **live:** Make GCP project and all credentials configurable via env vars ([580bd7c](https://github.com/WebFiori/ai/commit/580bd7c1220cc902d5e88995c15e7d3019acb888))


### Miscellaneous Chores

* Merge pull request [#126](https://github.com/WebFiori/ai/issues/126) from WebFiori/dev ([f63edf6](https://github.com/WebFiori/ai/commit/f63edf68adb111e4bc8d91f7cc98cb9c4ca3946f))
* Merge pull request [#128](https://github.com/WebFiori/ai/issues/128) from WebFiori/dev ([6b22594](https://github.com/WebFiori/ai/commit/6b225940f91fa47d3594e6e47db5d04a561cd362))

## [0.6.0](https://github.com/WebFiori/ai/compare/v0.5.9...v0.6.0) (2026-08-23)


### Features

* **testing:** Response recording and replay — VCR-style HTTP fixtures ([#34](https://github.com/WebFiori/ai/issues/34)) ([7a8ce63](https://github.com/WebFiori/ai/commit/7a8ce63782accd290dd77a8395f76ef12602c214))


### Bug Fixes

* **recording:** Convert file_put_contents warning to RuntimeException ([6fd0ac1](https://github.com/WebFiori/ai/commit/6fd0ac105639ec193dd5b1d50ca831762a2f1144))
* **recording:** Suppress PHP warning from file_put_contents on write failure ([645757d](https://github.com/WebFiori/ai/commit/645757d6356c6e98c3ae53f134017f4b58229b4a))


### Miscellaneous Chores

* Merge pull request [#119](https://github.com/WebFiori/ai/issues/119) from WebFiori/dev ([3beb9c3](https://github.com/WebFiori/ai/commit/3beb9c3dabe4b41d2248dde9284787f3d683ef68))

## [0.5.9](https://github.com/WebFiori/ai/compare/v0.5.8...v0.5.9) (2026-08-23)


### Features

* **routing:** Add ModelRouter with rule-based routing ([#84](https://github.com/WebFiori/ai/issues/84)) ([2d8b8ae](https://github.com/WebFiori/ai/commit/2d8b8aef718095399c7370b0c5ba08dacc2054e1))
* **routing:** Add tool-based routing to ModelRouter ([#85](https://github.com/WebFiori/ai/issues/85)) ([1c82fdf](https://github.com/WebFiori/ai/commit/1c82fdf16e98d867f73a3c0a0b0c81c1b5c1ff74))
* **routing:** RoutingStrategyInterface + built-in strategies ([#94](https://github.com/WebFiori/ai/issues/94)) ([dda1b60](https://github.com/WebFiori/ai/commit/dda1b60fc6efeba843692a7d8c79fae8668f1ec6))


### Miscellaneous Chores

* Merge pull request [#117](https://github.com/WebFiori/ai/issues/117) from WebFiori/dev ([b117a62](https://github.com/WebFiori/ai/commit/b117a6208ccc2cdc0e9e0856ed82d6572699c0c0))

## [0.5.8](https://github.com/WebFiori/ai/compare/v0.5.7...v0.5.8) (2026-08-22)


### Miscellaneous Chores

* Merge pull request [#115](https://github.com/WebFiori/ai/issues/115) from WebFiori/dev ([79713c7](https://github.com/WebFiori/ai/commit/79713c701fb998b4db861aecacb0fcc829996fce))

## [0.5.7](https://github.com/WebFiori/ai/compare/v0.5.4...v0.5.7) (2026-08-22)


### Features

* **core:** Implement model aliases ([#32](https://github.com/WebFiori/ai/issues/32)) ([f25f2df](https://github.com/WebFiori/ai/commit/f25f2dfbe0064affadd5a22e15e7ee63af79cbc7))
* **providers:** ProviderFormatterInterface + Vertex AI Model Garden ([#111](https://github.com/WebFiori/ai/issues/111), [#93](https://github.com/WebFiori/ai/issues/93)) ([3efb978](https://github.com/WebFiori/ai/commit/3efb9785e689c482d6c6088eed2555232dc09d63))
* **providers:** ProviderFormatterInterface + Vertex AI Model Garden (v0.5.5) ([68c30b9](https://github.com/WebFiori/ai/commit/68c30b95f2711ec5e471778d1ae6da7b33e258d8))


### Bug Fixes

* **live:** Update Model Garden test with correct model ID and quota handling ([c1b0395](https://github.com/WebFiori/ai/commit/c1b0395d33e2ba0b9621b0732cb312a83331ccf7))


### Miscellaneous Chores

* Merge pull request [#114](https://github.com/WebFiori/ai/issues/114) from WebFiori/dev ([35248e8](https://github.com/WebFiori/ai/commit/35248e83d90f136f6612531d5218478bfb811222))

## [0.5.4](https://github.com/WebFiori/ai/compare/v0.5.2...v0.5.4) (2026-08-19)


### Features

* **tools:** ToolResponse class and multimodal tool outputs ([#95](https://github.com/WebFiori/ai/issues/95)-[#98](https://github.com/WebFiori/ai/issues/98)) ([1db45fb](https://github.com/WebFiori/ai/commit/1db45fb33c2c28d632f98c7a927abcf2ccae6b49))


### Miscellaneous Chores

* Merge pull request [#109](https://github.com/WebFiori/ai/issues/109) from WebFiori/dev ([47379ce](https://github.com/WebFiori/ai/commit/47379ce4d16e047e65a4503989945727a4401dfd))

## [0.5.2](https://github.com/WebFiori/ai/compare/v0.5.1...v0.5.2) (2026-08-19)


### Features

* **google:** Add Interactions API message formatter ([#100](https://github.com/WebFiori/ai/issues/100)) ([5e3ef81](https://github.com/WebFiori/ai/commit/5e3ef81e868aa8ad79b9f149d8a1ab7820ed1f5e))
* **google:** Add Interactions API request builder ([#101](https://github.com/WebFiori/ai/issues/101)) ([39cadfd](https://github.com/WebFiori/ai/commit/39cadfd784083543998db71afb4653ad22bc88dd))
* **google:** Add Interactions API response parser ([#102](https://github.com/WebFiori/ai/issues/102)) ([75e3e5e](https://github.com/WebFiori/ai/commit/75e3e5e582d31681e2cd0e5a5b5c95aedd139cdc))
* **google:** Auto-detect API version from model name ([#99](https://github.com/WebFiori/ai/issues/99)) ([b2b3583](https://github.com/WebFiori/ai/commit/b2b35830a870dd8f3fbcec434abef0c48fc44b36))
* **google:** implement Gemini native image generation ([03d8fbb](https://github.com/WebFiori/ai/commit/03d8fbb4231c5f00b8628d58018dfd2a4d9f66d7))
* **google:** implement Gemini native image generation ([8a4aab6](https://github.com/WebFiori/ai/commit/8a4aab694605082b59ebd26cb5884ad7530446e6))
* **google:** Interactions API streaming support ([#104](https://github.com/WebFiori/ai/issues/104)) ([64d3bcb](https://github.com/WebFiori/ai/commit/64d3bcb83a089046682f06f954ad506272a73573))
* **google:** Support tool execution loop for Interactions API ([#103](https://github.com/WebFiori/ai/issues/103)) ([ade0b99](https://github.com/WebFiori/ai/commit/ade0b995f5f024b2965735d21aa6cbc092c88c7e))
* **resilience:** Implement provider fallback with automatic failover ([ad1f219](https://github.com/WebFiori/ai/commit/ad1f21930a639bacf2e9baee669aa86988cff513)), closes [#31](https://github.com/WebFiori/ai/issues/31)
* **tools:** enrich FileProcessing converter metadata ([d222111](https://github.com/WebFiori/ai/commit/d2221118f0e4172770fce1c6c9af8675ac85b47a))
* **tools:** enrich FileProcessing converter metadata ([b03a800](https://github.com/WebFiori/ai/commit/b03a8000c5b9b49bdd0aa487e59d49a8fa29b6e4))


### Bug Fixes

* **bedrock:** Fix SigV4 signature mismatch in streaming requests ([d4565dd](https://github.com/WebFiori/ai/commit/d4565dd023df3a3d0cf40b490ab9fccac57fe0f2))
* **google:** Update Interactions API to match real gemini-3.5-flash format ([fa33c22](https://github.com/WebFiori/ai/commit/fa33c22419076a3bfe766dd1de6128ffe662bef1))


### Miscellaneous Chores

* **main:** release 0.5.1 ([93e71cf](https://github.com/WebFiori/ai/commit/93e71cfc4a145eff64277cfe3456a233dda6ea8a))
* **main:** release 0.5.1 ([10b9b07](https://github.com/WebFiori/ai/commit/10b9b072f4b5e3e282f280114fa3e6c5a5663570))
* Merge pull request [#105](https://github.com/WebFiori/ai/issues/105) from WebFiori/dev ([7850f73](https://github.com/WebFiori/ai/commit/7850f73fb56ec42532525c4cba96fd251a5d4db4))
* Merge pull request [#107](https://github.com/WebFiori/ai/issues/107) from WebFiori/dev ([3b2d179](https://github.com/WebFiori/ai/commit/3b2d17904fdee2522b0e6aa133ca72bd39201399))
* Move credential files to keys/ directory ([b258f2b](https://github.com/WebFiori/ai/commit/b258f2b0806687e1b5e1a2d19e723650d79e8149))

## [0.5.1](https://github.com/WebFiori/ai/compare/v0.5.1...v0.5.1) (2026-08-19)


### Features

* **google:** implement Gemini native image generation ([03d8fbb](https://github.com/WebFiori/ai/commit/03d8fbb4231c5f00b8628d58018dfd2a4d9f66d7))
* **google:** implement Gemini native image generation ([8a4aab6](https://github.com/WebFiori/ai/commit/8a4aab694605082b59ebd26cb5884ad7530446e6))
* **resilience:** Implement provider fallback with automatic failover ([ad1f219](https://github.com/WebFiori/ai/commit/ad1f21930a639bacf2e9baee669aa86988cff513)), closes [#31](https://github.com/WebFiori/ai/issues/31)
* **tools:** enrich FileProcessing converter metadata ([d222111](https://github.com/WebFiori/ai/commit/d2221118f0e4172770fce1c6c9af8675ac85b47a))
* **tools:** enrich FileProcessing converter metadata ([b03a800](https://github.com/WebFiori/ai/commit/b03a8000c5b9b49bdd0aa487e59d49a8fa29b6e4))


### Miscellaneous Chores

* Merge pull request [#105](https://github.com/WebFiori/ai/issues/105) from WebFiori/dev ([7850f73](https://github.com/WebFiori/ai/commit/7850f73fb56ec42532525c4cba96fd251a5d4db4))

## [Unreleased]

### Features

* **resilience:** Implement provider fallback with automatic failover ([#31](https://github.com/WebFiori/ai/issues/31))
  - `FallbackProvider` wraps multiple providers with automatic failover
  - Three routing strategies: `sequential`, `round_robin`, `weighted`
  - Circuit breaker pattern to avoid hammering failing providers
  - Configurable failure conditions (which exceptions trigger failover)
  - Metrics callback for observability
  - Full `ProviderInterface` implementation - transparent to callers

## [0.5.1](https://github.com/WebFiori/ai/compare/v0.5.0...v0.5.1) (2026-08-16)


### Features

* **auth:** add Google ADC and AWS credential chain support ([892b3d2](https://github.com/WebFiori/ai/commit/892b3d29f31ed4a6ae94a4870264eb392648c330))
* RAG pipeline, FileContentExtractor, built-in tools grounding fix, Google ADC, AWS credential chain ([6f874dc](https://github.com/WebFiori/ai/commit/6f874dc39afa8c48a4c5c4e95b4fa5190e4f0e2f))
* **tools:** add FileContentExtractor universal file-to-text tool ([111224a](https://github.com/WebFiori/ai/commit/111224a2a25680aa366471df2f3ccb0f1a98a3b8)), closes [#61](https://github.com/WebFiori/ai/issues/61)
* **tools:** support provider-native built-in tools alongside function calling ([f10ab09](https://github.com/WebFiori/ai/commit/f10ab09c827392af96caaf37ee56c180d999caa1)), closes [#78](https://github.com/WebFiori/ai/issues/78)


### Miscellaneous Chores

* **main:** release 0.5.0 ([6a6fe3a](https://github.com/WebFiori/ai/commit/6a6fe3aeced556a811e3cddb28e8f814dee99f4e))
* Merge pull request [#80](https://github.com/WebFiori/ai/issues/80) from WebFiori/dev ([e80a842](https://github.com/WebFiori/ai/commit/e80a8420faeb5769fe4316d6ca365ee21ffb9eec))

## [0.5.0](https://github.com/WebFiori/ai/compare/v0.4.9...v0.5.0) (2026-08-15)


### Features

* **chat:** Implement structured output / JSON mode ([2e4d110](https://github.com/WebFiori/ai/commit/2e4d1107d221efcb0e7d1ebaae4c35793c9b4453)), closes [#30](https://github.com/WebFiori/ai/issues/30)
* **rag:** add RAG pipeline with document chunking and vector stores ([bc631d3](https://github.com/WebFiori/ai/commit/bc631d37c405756cece6e86e8428a0d310f5e6a2))
* **status:** Add real-time status events for progress tracking ([55666ab](https://github.com/WebFiori/ai/commit/55666abaeea2a8918aa330c5e1f1ac02897ed883)), closes [#69](https://github.com/WebFiori/ai/issues/69)
* **status:** Add StatusMessageFormatter for humanized status messages ([649ad5b](https://github.com/WebFiori/ai/commit/649ad5ba87546b4578146e89c65b3c942c59f659))


### Performance Improvements

* Avoid message re-formatting in tool loops and fetch images concurrently ([fd4bc0b](https://github.com/WebFiori/ai/commit/fd4bc0b21a17deadc3b7b4cfd22f4a74dabd94c0))


### Miscellaneous Chores

* Merge pull request [#74](https://github.com/WebFiori/ai/issues/74) from WebFiori/dev ([1fd61c1](https://github.com/WebFiori/ai/commit/1fd61c1e4b2cc3afeea1e440194ffb33a8374235))
* Merge pull request [#79](https://github.com/WebFiori/ai/issues/79) from WebFiori/dev ([3c4acaf](https://github.com/WebFiori/ai/commit/3c4acaf372832e6ace1e3b03cd60969b36541c93))

## [0.4.9](https://github.com/WebFiori/ai/compare/v0.4.8...v0.4.9) (2026-08-12)


### Miscellaneous Chores

* Merge pull request [#70](https://github.com/WebFiori/ai/issues/70) from WebFiori/dev ([5e0dc66](https://github.com/WebFiori/ai/commit/5e0dc66341f18acde9fa5d5ceaf9dc4dba18dfe3))

## [0.4.8](https://github.com/WebFiori/ai/compare/v0.4.7...v0.4.8) (2026-08-12)


### Features

* **chat:** expand multi-modal to support documents, audio, and video ([a73b3db](https://github.com/WebFiori/ai/commit/a73b3dbf0b752dfc31af38c4667471b4145a5fe1))
* **chat:** implement multi-modal support (images in chat) ([caa36e4](https://github.com/WebFiori/ai/commit/caa36e48edfceb71b9b856cc797afe69ad905ac6))
* **chat:** implement multi-modal support (images in chat) ([e12006d](https://github.com/WebFiori/ai/commit/e12006d82ee40b65ad7885c15c01437008db376e)), closes [#29](https://github.com/WebFiori/ai/issues/29)
* merge health checks into main ([eba9bed](https://github.com/WebFiori/ai/commit/eba9bed5bc5c99b0efc39f5ef32058de7ced8e61))


### Miscellaneous Chores

* Merge pull request [#58](https://github.com/WebFiori/ai/issues/58) from WebFiori/feat/audit-logging ([9d459c5](https://github.com/WebFiori/ai/commit/9d459c5495ef81e7b67771dd0cb6ce7e2d9bb15c))

## [0.4.7](https://github.com/WebFiori/ai/compare/v0.4.6...v0.4.7) (2026-08-10)


### Features

* **redaction:** implement PII redaction for logs and metrics ([e0a6b42](https://github.com/WebFiori/ai/commit/e0a6b42f7977ab57bb614e3802146de90fbcb36d)), closes [#26](https://github.com/WebFiori/ai/issues/26)


### Miscellaneous Chores

* Merge pull request [#56](https://github.com/WebFiori/ai/issues/56) from WebFiori/feat/pii-redaction ([5ce187b](https://github.com/WebFiori/ai/commit/5ce187b315dddeef1224a215f379fb060b51c4f5))

## [0.4.6](https://github.com/WebFiori/ai/compare/v0.4.5...v0.4.6) (2026-08-10)


### Features

* **metrics:** implement metrics collection via callback ([f1e117f](https://github.com/WebFiori/ai/commit/f1e117f73574bf923da50e9a4872f384df9147c7)), closes [#25](https://github.com/WebFiori/ai/issues/25)


### Bug Fixes

* remove debug file_put_contents from parseChatResponse ([094fdec](https://github.com/WebFiori/ai/commit/094fdecf817637f30c5a8a00adee8c87517f3918))


### Miscellaneous Chores

* Merge pull request [#55](https://github.com/WebFiori/ai/issues/55) from WebFiori/feat/metrics ([b38e830](https://github.com/WebFiori/ai/commit/b38e830e348a2d8b8a69407043b27e3f0a459eb6))

## [0.4.5](https://github.com/WebFiori/ai/compare/v0.4.3...v0.4.5) (2026-08-08)


### Features

* **context:** implement token counting and context window management ([ab164f1](https://github.com/WebFiori/ai/commit/ab164f16df64ab52a63a777002f9328a8d07a7a5))
* **context:** implement token counting and context window management ([20cc310](https://github.com/WebFiori/ai/commit/20cc310c1d1e484f500962ce2d39d60c6256502b)), closes [#28](https://github.com/WebFiori/ai/issues/28)
* **health:** implement provider health checks ([40411c7](https://github.com/WebFiori/ai/commit/40411c71103fe15c0c41592446556424a22ca5d0)), closes [#24](https://github.com/WebFiori/ai/issues/24)


### Miscellaneous Chores

* Merge pull request [#53](https://github.com/WebFiori/ai/issues/53) from WebFiori/feat/health-checks ([fbdcc01](https://github.com/WebFiori/ai/commit/fbdcc0177267368d96b3d1c71a56ea107d662671))

## [0.4.3](https://github.com/WebFiori/ai/compare/v0.4.0...v0.4.3) (2026-08-06)


### Features

* **cache:** implement response caching interface ([7efc501](https://github.com/WebFiori/ai/commit/7efc5016ec4dc5c34dc859a61e7e725bc1160a72)), closes [#23](https://github.com/WebFiori/ai/issues/23)
* **google:** support global location endpoint for Vertex AI ([fcf0322](https://github.com/WebFiori/ai/commit/fcf0322a816373b3b047458f4c9b46502ba42d27))
* **resilience:** rate limit header tracking ([2cc8b38](https://github.com/WebFiori/ai/commit/2cc8b38329456d07418cfe306a54feb30b283e40))
* **resilience:** rate limit tracking release trigger ([3ba16ad](https://github.com/WebFiori/ai/commit/3ba16adfe8ee543fb69f839047389042f2606661)), closes [#22](https://github.com/WebFiori/ai/issues/22)


### Bug Fixes

* cast empty functionCall args to object to avoid JSON list serialization ([5f916d0](https://github.com/WebFiori/ai/commit/5f916d0921feea8f8b266757c705fddb69713f2b))
* merge consecutive tool messages into single function role content for Gemini ([7f66ea3](https://github.com/WebFiori/ai/commit/7f66ea3d6d4d76300ce4d5a6bf763953696b08eb))
* preserve thought_signature and raw parts for Gemini tool calls ([6e8bad8](https://github.com/WebFiori/ai/commit/6e8bad8920eb7844d9f16b33f0e020e22ee17426))
* skip thought parts in parseChatResponse for Gemini thinking mode ([bc2a7ff](https://github.com/WebFiori/ai/commit/bc2a7ffdd3384755f12cc01d606d90eb638a6e2d))


### Miscellaneous Chores

* release v0.4.3 ([2070fc5](https://github.com/WebFiori/ai/commit/2070fc5373a029349351680edea34a9ccd805d1e))

## [0.4.0](https://github.com/WebFiori/ai/compare/v0.3.0...v0.4.0) (2026-07-26)


### Features

* **resilience:** implement retry with exponential backoff ([59bcb97](https://github.com/WebFiori/ai/commit/59bcb9716c60c83d1a40a13e3ed6f4525b2b70bd)), closes [#21](https://github.com/WebFiori/ai/issues/21)
* **resilience:** retry with exponential backoff ([c9d644f](https://github.com/WebFiori/ai/commit/c9d644fa0164e240bb5c447a48830c38120d2e6d))

## [0.3.0](https://github.com/WebFiori/ai/compare/v0.2.0...v0.3.0) (2026-07-26)


### Features

* **bedrock:** add API key authentication support ([f0da558](https://github.com/WebFiori/ai/commit/f0da5589e45c1dc1da899e85cd3a01198d670e87))
* **provider:** implement Anthropic Claude provider ([f6b0c62](https://github.com/WebFiori/ai/commit/f6b0c62c58d8fe355f535c9a571376d8f5c7b61e)), closes [#19](https://github.com/WebFiori/ai/issues/19)
* **provider:** implement AWS Bedrock provider ([1a27193](https://github.com/WebFiori/ai/commit/1a27193463d1400f7b377cf91050da64132f17b8)), closes [#20](https://github.com/WebFiori/ai/issues/20)


### Bug Fixes

* **bedrock:** implement EventStreamParser for Converse streaming ([9b8858d](https://github.com/WebFiori/ai/commit/9b8858da4121ebfe2cf52372061faca014788840))
* **google:** cast empty tool call args to object for valid JSON ([27b7a29](https://github.com/WebFiori/ai/commit/27b7a294102cbfde3858211bbd3ac183f6c0a951))
* **google:** ensure functionCall.args and functionResponse.response are always JSON objects ([922a517](https://github.com/WebFiori/ai/commit/922a517083142a4574bd884bd1c3711c654fcb6f))


### Miscellaneous Chores

* Merge pull request [#46](https://github.com/WebFiori/ai/issues/46) from WebFiori/dev ([c9ab008](https://github.com/WebFiori/ai/commit/c9ab008aa73511ad1decb0f74ab4df1246e09f48))

## [0.2.0](https://github.com/WebFiori/ai/compare/v0.1.0...v0.2.0) (2026-07-15)


### Features

* **embeddings:** implement vector storage interface ([db69891](https://github.com/WebFiori/ai/commit/db69891f9af4dbb46d9a168bc548b3176d126aec)), closes [#12](https://github.com/WebFiori/ai/issues/12)
* **google:** add api_key authentication for Gemini API ([2c91341](https://github.com/WebFiori/ai/commit/2c91341710795967970e2ccea9f4c1f1b47756e4))
* **tools:** implement tool/function calling support ([56c9ba6](https://github.com/WebFiori/ai/commit/56c9ba684750a99f80768c58d084298b2f3bffca)), closes [#13](https://github.com/WebFiori/ai/issues/13)


### Bug Fixes

* **google:** support Gemini API embeddings and switch examples to Google ([76c28c4](https://github.com/WebFiori/ai/commit/76c28c45841a577643dc64184562cf6496afaeee))


### Miscellaneous Chores

* Merge pull request [#43](https://github.com/WebFiori/ai/issues/43) from WebFiori/dev ([dfed72d](https://github.com/WebFiori/ai/commit/dfed72deddbc969e58eb3c0f8ae8443172bb0775))
* switch line endings to LF in .gitattributes ([71fd3a8](https://github.com/WebFiori/ai/commit/71fd3a8ac165d55616574d8124c272af39835cc7))

## 0.1.0 (2026-07-06)


### Features

* **chat:** implement chat completions base in AbstractProvider ([c1b0ffa](https://github.com/WebFiori/ai/commit/c1b0ffab5597fd0196b7eceb37cfd1588d458f7f)), closes [#6](https://github.com/WebFiori/ai/issues/6)
* **chat:** implement SSE streaming parser ([cd6d77a](https://github.com/WebFiori/ai/commit/cd6d77a1aab16fcd4bf4263c0da2a06a0d605028)), closes [#7](https://github.com/WebFiori/ai/issues/7)
* **conversation:** implement conversation management with swappable storage ([ff3c1cc](https://github.com/WebFiori/ai/commit/ff3c1cc467d1d4c41108b7b9b5776822788ea7a4)), closes [#10](https://github.com/WebFiori/ai/issues/10)
* **core:** define core interfaces and abstractions ([4145e14](https://github.com/WebFiori/ai/commit/4145e14fa9429187b1b06a4aa3f3508d4764661e)), closes [#2](https://github.com/WebFiori/ai/issues/2)
* **core:** implement exception hierarchy ([1497197](https://github.com/WebFiori/ai/commit/14971975e67155e92f40a9696aed7e1df1e92a6e)), closes [#4](https://github.com/WebFiori/ai/issues/4)
* **core:** implement logging via callback ([5e20744](https://github.com/WebFiori/ai/commit/5e207449e4ea02e2b750a779f5d8330e379a03e5)), closes [#5](https://github.com/WebFiori/ai/issues/5)
* **http:** implement cURL-based HTTP client ([2c331f0](https://github.com/WebFiori/ai/commit/2c331f0d22d55005768ea47a9464f6d1bb0363b7)), closes [#3](https://github.com/WebFiori/ai/issues/3)
* **project:** initial project scaffolding ([0e7df5c](https://github.com/WebFiori/ai/commit/0e7df5c9b8bb0941032fb4286266b0e05cac9965)), closes [#1](https://github.com/WebFiori/ai/issues/1)
* **provider:** implement GCP Vertex AI provider ([8f68bf1](https://github.com/WebFiori/ai/commit/8f68bf1768506886ab4b99d467c8c999109540a1)), closes [#9](https://github.com/WebFiori/ai/issues/9)
* **provider:** implement OpenAI provider ([f62a7ff](https://github.com/WebFiori/ai/commit/f62a7ff310d067734fedc5822f51ec5c665e67fd)), closes [#8](https://github.com/WebFiori/ai/issues/8)


### Miscellaneous Chores

* Merge pull request [#40](https://github.com/WebFiori/ai/issues/40) from WebFiori/dev ([bcbc090](https://github.com/WebFiori/ai/commit/bcbc090f887109f0acc2b6ad83a5223c37db6520))

## Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
