<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# OpenAI integration in Nextcloud

[![REUSE status](https://api.reuse.software/badge/github.com/nextcloud/integration_openai)](https://api.reuse.software/info/github.com/nextcloud/integration_openai)

:warning: The smart pickers have been removed from this app
as they are now included in the [Assistant app](https://apps.nextcloud.com/apps/assistant).

This app lets you connect any number of OpenAI-compatible services and pick, per service, which of their
models you want to expose. Every selected model is registered as its own set of providers, named after the
model, so you can offer several models side by side and choose between them in the AI admin settings.

Per modality, the following providers are registered for each selected model:

* Text models: Free prompt, Chat, Chat with tools, Summarize, Headline, Topics, Context Write, Reformulate,
  Improve, Emoji, Change tone, Proofread, Reformat paragraphs and Translate (plus OCR, image analysis and
  audio chat when the service accepts the matching attachments)
* Image models: image generation, also with an LLM-improved prompt
* Transcription models: transcription, subtitles and transcription with paragraph reformatting
* Speech models: text to speech

:warning: Context Write, Summarize, Headline and Reformulate have mainly been tested with OpenAI.
They might work when connecting to other services, without any guarantee.

Instead of connecting to the OpenAI API for these, you can also connect to a self-hosted [LocalAI](https://localai.io) instance or [Ollama](https://ollama.com/) instance
or to any service that implements an API similar to the OpenAI one, for example [MistralAI](https://mistral.ai),
[IONOS AI Model Hub](https://docs.ionos.com/cloud/ai/ai-model-hub) or [OpenRouter](https://openrouter.ai).
See [the list of supported providers](docs/supported_providers.md) for more services and their service URLs.  
Make sure to use the OpenAI-compatible endpoint instead of the custom ones they provide.

:warning: This app is mainly tested with OpenAI. We do not guarantee it works perfectly
with other services that implement OpenAI-compatible APIs with slight differences.

## Improve AI task pickup speed

To avoid task processing execution delay, setup at 4 background job workers in the main server (where Nextcloud is installed). The setup process is documented here: https://docs.nextcloud.com/server/latest/admin_manual/ai/overview.html#improve-ai-task-pickup-speed

## Ethical AI Rating
### Rating for Text generation using ChatGPT via the OpenAI API: 🔴

Negative:
* The software for training and inference of this model is proprietary, limiting running it locally or training by yourself
* The trained model is not freely available, so the model can not be run on-premises
* The training data is not freely available, limiting the ability of external parties to check and correct for bias or optimise the model's performance and CO2 usage.


### Rating for Translation using ChatGPT via the OpenAI API: 🔴

Negative:
* The software for training and inference of this model is proprietary, limiting running it locally or training by yourself
* The trained model is not freely available, so the model can not be run on-premises
* The training data is not freely available, limiting the ability of external parties to check and correct for bias or optimise the model's performance and CO2 usage.

### Rating for Image generation using DALL·E via the OpenAI API: 🔴

Negative:
* The software for training and inferencing of this model is proprietary, limiting running it locally or training by yourself
* The trained model is not freely available, so the model can not be ran on-premises
* The training data is not freely available, limiting the ability of external parties to check and correct for bias or optimise the model’s performance and CO2 usage.


### Rating for Speech-To-Text using Whisper via the OpenAI API: 🟡

Positive:
* The software for training and inferencing of this model is open source
* The trained model is freely available, and thus can run on-premise

Negative:
* The training data is not freely available, limiting the ability of external parties to check and correct for bias or optimise the model’s performance and CO2 usage.

### Rating for Text-To-Speech via the OpenAI API: 🔴

Negative:
* The software for training and inferencing of this model is proprietary, limiting running it locally or training by yourself
* The trained model is not freely available, so the model can not be ran on-premises
* The training data is not freely available, limiting the ability of external parties to check and correct for bias or optimise the model’s performance and CO2 usage.


### Rating for Text generation via LocalAI: 🟢

Positive:
* The software for training and inferencing of this model is open source
* The trained model is freely available, and thus can be ran on-premises
* The training data is freely available, making it possible to check or correct for bias or optimise the performance and CO2 usage.


### Rating for Image generation using Stable Diffusion via LocalAI : 🟡

Positive:
* The software for training and inferencing of this model is open source
* The trained model is freely available, and thus can be ran on-premises

Negative:
* The training data is not freely available, limiting the ability of external parties to check and correct for bias or optimise the model’s performance and CO2 usage.


### Rating for Speech-To-Text using Whisper via LocalAI: 🟡

Positive:
* The software for training and inferencing of this model is open source
* The trained model is freely available, and thus can be ran on-premises

Negative:
* The training data is not freely available, limiting the ability of external parties to check and correct for bias or optimise the model’s performance and CO2 usage.


Learn more about the Nextcloud Ethical AI Rating [in our blog](https://nextcloud.com/blog/nextcloud-ethical-ai-rating/).

## 🔧 Configuration

### Admin settings

There is an "Artificial intelligence" section in the **admin** settings where you can:
* Connect any number of services: OpenAI, LocalAI instances or any other remote service with an OpenAI-compatible API
* Set the API key (or basic auth credentials) of each service
* Select, per service and per modality, which models are exposed as providers
* Configure the request behaviour, the usage quotas and the quota rules of each service, as well as the instance-wide quota period

### Personal settings

There is an "Artificial intelligence" section in the **personal** settings where users can set their personal API key or basic auth credentials
for each connected service, as well as view their usage quota per service. Using your own credentials for a service lifts that service's quotas.
Users can also choose to disable the Nextcloud Assistant even if the Assistant app is installed.

## Audit log

When the `admin_audit` app is enabled, these actions are written to the audit log. Secrets such as API keys and passwords are never logged. Service updates list the names of the submitted settings, which include unchanged ones, as the admin form always submits all of them. The operation ids are attached on Nextcloud 36 and later.

| Operation | Logged when |
|---|---|
| `integration_openai.service.created` | An admin adds a service |
| `integration_openai.service.updated` | An admin changes the settings of a service or auto-detects its modalities |
| `integration_openai.service_credentials.updated` | An admin changes the URL or the credentials of a service |
| `integration_openai.service.deleted` | An admin deletes a service |
| `integration_openai.user_credentials.updated` | A user saves or removes their own credentials for a service |
| `integration_openai.quota_rule.created` | An admin adds a quota rule |
| `integration_openai.quota_rule.updated` | An admin changes a quota rule |
| `integration_openai.quota_rule.deleted` | An admin deletes a quota rule |
| `integration_openai.admin_config.updated` | An admin changes the quota period or the usage storage time |
| `integration_openai.quota_usage.exported` | An admin downloads the quota usage of the users |
