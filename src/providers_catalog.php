<?php
/**
 * Its2Pawan AI Builder — AI provider catalog for BYOK (Bring Your Own Key).
 *
 * providers_catalog() returns every provider a user can plug their own API
 * key into. Each entry:
 *   slug            stable id stored in user_api_keys.provider_slug
 *   name            display name
 *   tier            'free' | 'paid' | 'both'
 *                   free = usable without paying (free tier / local / no key)
 *                   paid = needs a paid account or paid credits
 *                   both = has a real free tier AND paid plans, so it counts
 *                          towards both the free and the paid totals
 *   base_url        API base URL, or '' when it is account-specific
 *                   (the user must paste their own — see free_tier_note)
 *   adapter         openai-compatible | gemini | anthropic | cohere |
 *                   ollama | custom
 *   example_models  example model ids (check the provider for the live list)
 *   free_tier_note  honest, qualitative note — no invented quotas; free
 *                   tiers change often, always check the provider's site
 *   signup_url      where to create an account / API key
 *
 * Only well-known public endpoints are hard-coded. When a base URL depends
 * on the user's account/region/resource (Cloudflare account id, Azure
 * resource, Bedrock/Vertex project, ...) base_url is '' and the note tells
 * the user what to paste. Nothing here is guessed.
 *
 * Counts (asserted in tests): free-capable (free+both) >= 30,
 * paid-capable (paid+both) >= 20.
 */

declare(strict_types=1);

/** @return array<int, array{slug:string,name:string,tier:string,base_url:string,adapter:string,example_models:array<int,string>,free_tier_note:string,signup_url:string}> */
function providers_catalog(): array
{
    $p = static fn(
        string $slug,
        string $name,
        string $tier,
        string $baseUrl,
        string $adapter,
        array $models,
        string $note,
        string $signup
    ): array => [
        'slug'           => $slug,
        'name'           => $name,
        'tier'           => $tier,
        'base_url'       => $baseUrl,
        'adapter'        => $adapter,
        'example_models' => $models,
        'free_tier_note' => $note,
        'signup_url'     => $signup,
    ];

    return [
        /* ------------------------------------------------ free / both tiers */
        $p('groq', 'Groq', 'both', 'https://api.groq.com/openai/v1', 'openai-compatible',
            ['llama-3.3-70b-versatile', 'llama-3.1-8b-instant', 'openai/gpt-oss-120b'],
            'Generous free tier with rate limits; very fast inference. Paid plans raise the limits.',
            'https://console.groq.com/keys'),
        $p('google-gemini', 'Google Gemini (AI Studio)', 'both',
            'https://generativelanguage.googleapis.com/v1beta/openai/', 'gemini',
            ['gemini-2.5-flash', 'gemini-2.5-pro', 'gemini-2.0-flash'],
            'Free tier in Google AI Studio (rate-limited, some models excluded). Paid tier via Google Cloud billing.',
            'https://aistudio.google.com/apikey'),
        $p('openrouter', 'OpenRouter', 'both', 'https://openrouter.ai/api/v1', 'openai-compatible',
            ['openai/gpt-4o-mini', 'anthropic/claude-sonnet-4', 'meta-llama/llama-3.3-70b-instruct:free'],
            'One key for hundreds of models. Models with a :free suffix are free (rate-limited); the rest are pay-as-you-go.',
            'https://openrouter.ai/keys'),
        $p('cerebras', 'Cerebras', 'both', 'https://api.cerebras.ai/v1', 'openai-compatible',
            ['llama-3.3-70b', 'llama3.1-8b', 'qwen-3-32b'],
            'Free tier with daily token limits; extremely fast. Paid plans for higher throughput.',
            'https://cloud.cerebras.ai'),
        $p('sambanova', 'SambaNova Cloud', 'both', 'https://api.sambanova.ai/v1', 'openai-compatible',
            ['Meta-Llama-3.3-70B-Instruct', 'DeepSeek-R1', 'Qwen3-32B'],
            'Free tier for developers with rate limits; paid plans available.',
            'https://cloud.sambanova.ai'),
        $p('mistral', 'Mistral AI', 'both', 'https://api.mistral.ai/v1', 'openai-compatible',
            ['mistral-large-latest', 'mistral-small-latest', 'codestral-latest'],
            'Free "Experiment" plan in La Plateforme (rate-limited, data may be used for training); paid Scale plan for production.',
            'https://console.mistral.ai/api-keys'),
        $p('together', 'Together AI', 'both', 'https://api.together.xyz/v1', 'openai-compatible',
            ['meta-llama/Llama-3.3-70B-Instruct-Turbo', 'deepseek-ai/DeepSeek-R1', 'Qwen/Qwen2.5-Coder-32B-Instruct'],
            'New accounts may get starter credits; after that pay-as-you-go per token. Check current offers.',
            'https://api.together.xyz/settings/api-keys'),
        $p('fireworks', 'Fireworks AI', 'both', 'https://api.fireworks.ai/inference/v1', 'openai-compatible',
            ['accounts/fireworks/models/llama-v3p3-70b-instruct', 'accounts/fireworks/models/deepseek-r1'],
            'Starter credits for new accounts, then pay-as-you-go. Check current offers.',
            'https://fireworks.ai/account/api-keys'),
        $p('deepseek', 'DeepSeek', 'both', 'https://api.deepseek.com/v1', 'openai-compatible',
            ['deepseek-chat', 'deepseek-reasoner'],
            'Very cheap pay-as-you-go; new accounts have historically received free starter tokens — check current offer.',
            'https://platform.deepseek.com/api_keys'),
        $p('xai', 'xAI (Grok)', 'both', 'https://api.x.ai/v1', 'openai-compatible',
            ['grok-4', 'grok-3', 'grok-3-mini'],
            'Pay-as-you-go; xAI has run free-credit programs for developers — check the console for current offers.',
            'https://console.x.ai'),
        $p('nvidia-nim', 'NVIDIA NIM (build.nvidia.com)', 'both',
            'https://integrate.api.nvidia.com/v1', 'openai-compatible',
            ['meta/llama-3.3-70b-instruct', 'deepseek-ai/deepseek-r1', 'nvidia/llama-3.3-nemotron-super-49b-v1'],
            'Free developer credits / rate-limited free access on build.nvidia.com; paid via NVIDIA AI Enterprise.',
            'https://build.nvidia.com'),
        $p('siliconflow', 'SiliconFlow', 'both', 'https://api.siliconflow.com/v1', 'openai-compatible',
            ['deepseek-ai/DeepSeek-R1', 'Qwen/Qwen2.5-Coder-32B-Instruct', 'meta-llama/Llama-3.3-70B-Instruct'],
            'Some small models are free; larger models are pay-as-you-go. Check the model list for free tags.',
            'https://cloud.siliconflow.com/account/ak'),
        $p('novita', 'Novita AI', 'both', 'https://api.novita.ai/v3/openai', 'openai-compatible',
            ['deepseek/deepseek-r1', 'meta-llama/llama-3.3-70b-instruct', 'qwen/qwen-2.5-coder-32b-instruct'],
            'Starter credits for new accounts, then pay-as-you-go. Check current offers.',
            'https://novita.ai/settings/key-management'),
        $p('hyperbolic', 'Hyperbolic', 'both', 'https://api.hyperbolic.xyz/v1', 'openai-compatible',
            ['meta-llama/Meta-Llama-3.3-70B-Instruct', 'deepseek-ai/DeepSeek-R1', 'Qwen/Qwen2.5-Coder-32B-Instruct'],
            'Starter credits for new accounts, then pay-as-you-go. Check current offers.',
            'https://app.hyperbolic.xyz/settings'),
        $p('chutes', 'Chutes', 'both', 'https://llm.chutes.ai/v1', 'openai-compatible',
            ['deepseek-ai/DeepSeek-R1', 'Qwen/Qwen2.5-Coder-32B-Instruct'],
            'Community-run inference with a free/low-cost tier; paid plans for higher limits. Check current pricing.',
            'https://chutes.ai'),
        $p('alibaba-dashscope', 'Alibaba Cloud DashScope (Qwen)', 'both',
            'https://dashscope-intl.aliyuncs.com/compatible-mode/v1', 'openai-compatible',
            ['qwen-plus', 'qwen-max', 'qwen2.5-coder-32b-instruct'],
            'Free quota for new users on many Qwen models (international endpoint above); then pay-as-you-go.',
            'https://bailian.console.aliyun.com'),
        $p('zhipu', 'Zhipu AI (GLM)', 'both', 'https://open.bigmodel.cn/api/paas/v4/', 'openai-compatible',
            ['glm-4-flash', 'glm-4-plus', 'glm-4.5'],
            'GLM-4-Flash has been offered free; other models pay-as-you-go with new-user token packs. Check current offers.',
            'https://open.bigmodel.cn/usercenter/apikeys'),
        $p('moonshot', 'Moonshot AI (Kimi)', 'both', 'https://api.moonshot.ai/v1', 'openai-compatible',
            ['kimi-k2-0711-preview', 'moonshot-v1-128k', 'moonshot-v1-32k'],
            'New accounts may receive starter vouchers; then pay-as-you-go. Check current offers.',
            'https://platform.moonshot.ai/console/api-keys'),
        $p('minimax', 'MiniMax', 'both', 'https://api.minimax.io/v1', 'openai-compatible',
            ['MiniMax-M1', 'MiniMax-Text-01'],
            'Trial credits for new accounts, then pay-as-you-go. Check current offers.',
            'https://platform.minimax.io'),
        $p('ollama', 'Ollama (local)', 'free', 'http://localhost:11434/v1', 'ollama',
            ['llama3.1', 'qwen2.5-coder', 'deepseek-r1'],
            '100% free and private: runs on your own machine. No API key needed (any placeholder works). '
            . 'Only reachable when this site runs on the same machine/network as Ollama.',
            'https://ollama.com/download'),
        $p('lm-studio', 'LM Studio (local)', 'free', 'http://localhost:1234/v1', 'openai-compatible',
            ['local-model'],
            '100% free and private: runs on your own machine, start its local server first. No API key needed. '
            . 'Only reachable when this site runs on the same machine/network as LM Studio.',
            'https://lmstudio.ai/download'),
        $p('pollinations', 'Pollinations', 'free', 'https://text.pollinations.ai/openai', 'openai-compatible',
            ['openai', 'mistral', 'deepseek'],
            'Free community API, works without a key (a token raises limits). Best-effort availability.',
            'https://pollinations.ai'),
        $p('github-models', 'GitHub Models', 'free', 'https://models.github.ai/inference', 'openai-compatible',
            ['openai/gpt-4o-mini', 'meta/Llama-3.3-70B-Instruct', 'deepseek/DeepSeek-R1'],
            'Free with a GitHub account (use a GitHub personal access token as the key); rate limits depend on your GitHub plan. For prototyping.',
            'https://github.com/marketplace/models'),
        $p('huggingface', 'Hugging Face Inference', 'both', 'https://router.huggingface.co/v1', 'openai-compatible',
            ['meta-llama/Llama-3.3-70B-Instruct', 'Qwen/Qwen2.5-Coder-32B-Instruct', 'deepseek-ai/DeepSeek-R1'],
            'Small free monthly credits with a Hugging Face account; then pay-as-you-go via inference providers.',
            'https://huggingface.co/settings/tokens'),
        $p('cloudflare-workers-ai', 'Cloudflare Workers AI', 'both', '', 'openai-compatible',
            ['@cf/meta/llama-3.3-70b-instruct-fp8-fast', '@cf/qwen/qwen2.5-coder-32b-instruct'],
            'Free daily neuron allowance on the Workers free plan. Base URL is account-specific — paste yours: '
            . 'https://api.cloudflare.com/client/v4/accounts/{your-account-id}/ai/v1',
            'https://dash.cloudflare.com'),
        $p('cohere', 'Cohere', 'both', 'https://api.cohere.com/v2', 'cohere',
            ['command-a-03-2025', 'command-r-plus', 'command-r'],
            'Free trial key with rate limits for evaluation; production keys are paid.',
            'https://dashboard.cohere.com/api-keys'),
        $p('deepinfra', 'DeepInfra', 'both', 'https://api.deepinfra.com/v1/openai', 'openai-compatible',
            ['meta-llama/Meta-Llama-3.3-70B-Instruct', 'deepseek-ai/DeepSeek-R1', 'Qwen/Qwen2.5-Coder-32B-Instruct'],
            'Cheap pay-as-you-go; new accounts may get starter credit. Check current offers.',
            'https://deepinfra.com/dash/api_keys'),
        // Providers whose exact API base depends on account/region/plan:
        // base_url stays empty on purpose — paste the base URL from their docs.
        $p('scaleway', 'Scaleway Generative APIs', 'both', '', 'openai-compatible',
            [],
            'Free tier available on Scaleway. Base URL depends on your project/region — paste the OpenAI-compatible base URL from the Scaleway console/docs.',
            'https://console.scaleway.com'),
        $p('ovhcloud', 'OVHcloud AI Endpoints', 'both', '', 'openai-compatible',
            [],
            'Free tier / trial available. Base URL is endpoint-specific — paste the OpenAI-compatible base URL from the OVHcloud control panel.',
            'https://www.ovhcloud.com/en/public-cloud/ai-endpoints/'),
        $p('kluster', 'Kluster AI', 'both', '', 'openai-compatible',
            [],
            'Free tier available. Paste the OpenAI-compatible base URL from your Kluster dashboard/docs.',
            'https://www.kluster.ai'),
        $p('stepfun', 'StepFun (Step)', 'both', '', 'openai-compatible',
            ['step-2-16k'],
            'Trial credits for new accounts. Paste the OpenAI-compatible base URL from the StepFun platform docs.',
            'https://platform.stepfun.com'),
        $p('baidu-qianfan', 'Baidu Qianfan (ERNIE)', 'both', '', 'openai-compatible',
            ['ernie-4.0-turbo-8k'],
            'Free quota on some ERNIE models. Paste the OpenAI-compatible base URL from the Qianfan console/docs.',
            'https://cloud.baidu.com/product/wenxinworkshop'),
        $p('tencent-hunyuan', 'Tencent Hunyuan', 'both', '', 'openai-compatible',
            ['hunyuan-turbo'],
            'Free quota for new users. Paste the OpenAI-compatible base URL from the Tencent Cloud console/docs.',
            'https://cloud.tencent.com/product/hunyuan'),
        $p('volcengine-ark', 'Volcengine Ark (Doubao)', 'both', '', 'openai-compatible',
            ['doubao-seed-1.6'],
            'Free token packs for new users. Base URL/endpoint id is account-specific — paste the OpenAI-compatible base URL from the Ark console.',
            'https://www.volcengine.com/product/ark'),
        $p('aihubmix', 'AIHubMix', 'both', '', 'openai-compatible',
            [],
            'Aggregator with free trial credit. Paste the OpenAI-compatible base URL from your AIHubMix dashboard.',
            'https://aihubmix.com'),
        $p('puter', 'Puter', 'free', '', 'custom',
            [],
            'Free for developers via Puter.js in the browser (user-pays model). No standard server-side API key/base URL — '
            . 'only use this if you have a Puter-compatible endpoint to paste; otherwise pick another free provider.',
            'https://puter.com'),

        /* ---------------------------------------------------------- paid */
        $p('openai', 'OpenAI', 'paid', 'https://api.openai.com/v1', 'openai-compatible',
            ['gpt-4o-mini', 'gpt-4o', 'o4-mini'],
            'Paid pay-as-you-go (prepaid credits). No general free API tier.',
            'https://platform.openai.com/api-keys'),
        $p('anthropic', 'Anthropic (Claude)', 'paid', 'https://api.anthropic.com', 'anthropic',
            ['claude-sonnet-4-5', 'claude-opus-4-1', 'claude-haiku-4-5'],
            'Paid pay-as-you-go (prepaid credits). Small trial credit may be offered to new accounts.',
            'https://console.anthropic.com/settings/keys'),
        $p('azure-openai', 'Azure OpenAI', 'paid', '', 'openai-compatible',
            ['gpt-4o-mini', 'gpt-4o'],
            'Paid via your Azure subscription. Base URL is resource-specific — paste yours, e.g. '
            . 'https://{your-resource}.openai.azure.com/openai/v1 (model = your deployment name).',
            'https://portal.azure.com'),
        $p('aws-bedrock', 'AWS Bedrock', 'paid', '', 'custom',
            ['anthropic.claude-sonnet-4-5', 'meta.llama3-3-70b-instruct-v1:0'],
            'Paid via your AWS account (IAM credentials / Bedrock API key, region-specific). '
            . 'Not a plain OpenAI-compatible endpoint — paste a compatible gateway base URL if you run one.',
            'https://aws.amazon.com/bedrock/'),
        $p('google-vertex', 'Google Vertex AI', 'paid', '', 'gemini',
            ['gemini-2.5-flash', 'gemini-2.5-pro'],
            'Paid via Google Cloud billing. Endpoint depends on your project/location and uses Google auth — '
            . 'paste your Vertex OpenAI-compatible base URL, or use the free Google Gemini (AI Studio) entry instead.',
            'https://cloud.google.com/vertex-ai'),
        $p('replicate', 'Replicate', 'paid', '', 'custom',
            ['meta/meta-llama-3-70b-instruct', 'deepseek-ai/deepseek-r1'],
            'Paid pay-per-run. Replicate uses its own predictions API (not OpenAI-compatible chat) — '
            . 'paste a compatible gateway base URL if you run one.',
            'https://replicate.com/account/api-tokens'),
        $p('perplexity', 'Perplexity', 'paid', 'https://api.perplexity.ai', 'openai-compatible',
            ['sonar', 'sonar-pro', 'sonar-reasoning-pro'],
            'Paid pay-as-you-go; answers include web search/citations. API credits are separate from Perplexity Pro.',
            'https://www.perplexity.ai/settings/api'),
        $p('ai21', 'AI21 Labs (Jamba)', 'paid', 'https://api.ai21.com/studio/v1', 'openai-compatible',
            ['jamba-large', 'jamba-mini'],
            'Paid pay-as-you-go; trial credits may be offered to new accounts.',
            'https://studio.ai21.com/account/api-key'),
        $p('voyage', 'Voyage AI', 'paid', 'https://api.voyageai.com/v1', 'openai-compatible',
            ['voyage-3.5', 'voyage-code-3'],
            'Paid embeddings/reranking API (not chat) — useful for search features, not for generating projects.',
            'https://dash.voyageai.com/api-keys'),
        $p('writer', 'Writer (Palmyra)', 'paid', 'https://api.writer.com/v1', 'openai-compatible',
            ['palmyra-x5', 'palmyra-x4'],
            'Paid plans / pay-as-you-go for Palmyra models.',
            'https://dev.writer.com'),
        $p('reka', 'Reka AI', 'paid', '', 'custom',
            ['reka-flash', 'reka-core'],
            'Paid API (trial access may be available). Paste the base URL from your Reka dashboard/docs.',
            'https://www.reka.ai'),
        $p('upstage', 'Upstage (Solar)', 'paid', 'https://api.upstage.ai/v1', 'openai-compatible',
            ['solar-pro2', 'solar-mini'],
            'Paid pay-as-you-go; trial credits may be offered to new accounts.',
            'https://console.upstage.ai/api-keys'),
        $p('ibm-watsonx', 'IBM watsonx.ai', 'paid', '', 'custom',
            ['meta-llama/llama-3-3-70b-instruct', 'ibm/granite-3-8b-instruct'],
            'Paid via IBM Cloud (project + region specific, IAM auth). Paste a compatible gateway base URL if you run one.',
            'https://www.ibm.com/watsonx'),
        $p('oracle-oci', 'Oracle Cloud Generative AI', 'paid', '', 'custom',
            ['cohere.command-r-plus', 'meta.llama-3.3-70b-instruct'],
            'Paid via Oracle Cloud (compartment + region specific, OCI signing). Paste a compatible gateway base URL if you run one.',
            'https://www.oracle.com/artificial-intelligence/generative-ai/'),
        $p('01ai', '01.AI (Yi)', 'paid', 'https://api.lingyiwanwu.com/v1', 'openai-compatible',
            ['yi-large', 'yi-medium', 'yi-spark'],
            'Paid pay-as-you-go; new-user vouchers may be offered.',
            'https://platform.lingyiwanwu.com/apikeys'),
        $p('baichuan', 'Baichuan AI', 'paid', 'https://api.baichuan-ai.com/v1', 'openai-compatible',
            ['Baichuan4-Turbo', 'Baichuan4-Air'],
            'Paid pay-as-you-go; trial tokens may be offered to new accounts.',
            'https://platform.baichuan-ai.com/console/apikey'),
        $p('aleph-alpha', 'Aleph Alpha', 'paid', '', 'custom',
            ['pharia-1-llm-7b-control'],
            'Paid / enterprise API. Paste the base URL from your Aleph Alpha account/docs.',
            'https://aleph-alpha.com'),
        $p('snowflake-cortex', 'Snowflake Cortex', 'paid', '', 'custom',
            ['llama3.3-70b', 'claude-sonnet-4-5'],
            'Paid via your Snowflake account (account/region specific). Paste a compatible gateway base URL if you run one.',
            'https://www.snowflake.com/en/data-cloud/cortex/'),
        $p('databricks', 'Databricks Foundation Models', 'paid', '', 'openai-compatible',
            ['databricks-meta-llama-3-3-70b-instruct', 'databricks-claude-sonnet-4-5'],
            'Paid via your Databricks workspace. Base URL is workspace-specific — paste your serving-endpoints base URL.',
            'https://www.databricks.com/product/machine-learning'),
        $p('modal', 'Modal (self-hosted endpoints)', 'paid', '', 'openai-compatible',
            [],
            'Pay for GPU time to run your own model endpoint (e.g. vLLM). Paste your deployed OpenAI-compatible endpoint URL.',
            'https://modal.com'),
    ];
}

/** One catalog entry by slug, or null. */
function provider_catalog_by_slug(string $slug): ?array
{
    foreach (providers_catalog() as $provider) {
        if ($provider['slug'] === $slug) {
            return $provider;
        }
    }
    return null;
}

/**
 * Catalog counts. 'both' providers count towards free AND paid.
 * @return array{total:int,free:int,paid:int,free_only:int,paid_only:int,both:int}
 */
function providers_catalog_counts(): array
{
    $counts = ['total' => 0, 'free' => 0, 'paid' => 0,
               'free_only' => 0, 'paid_only' => 0, 'both' => 0];
    foreach (providers_catalog() as $provider) {
        $counts['total']++;
        if ($provider['tier'] === 'free' || $provider['tier'] === 'both') {
            $counts['free']++;
        }
        if ($provider['tier'] === 'paid' || $provider['tier'] === 'both') {
            $counts['paid']++;
        }
        if ($provider['tier'] === 'free') {
            $counts['free_only']++;
        } elseif ($provider['tier'] === 'paid') {
            $counts['paid_only']++;
        } else {
            $counts['both']++;
        }
    }
    return $counts;
}
