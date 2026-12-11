<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Supported providers

This app talks to any AI service or provider that implements an OpenAI-compatible API.
To add a service, go to the admin settings, set its **Service URL** to the OpenAI-compatible base URL
(the part before `/chat/completions`, `/models`, ...) and enter the API key.
The models are then listed from the service's `/models` endpoint.

Make sure to use the OpenAI-compatible endpoint of a provider instead of the custom ones they provide.

> [!WARNING]
> **This app is mainly tested with IONOS, OpenAI, LocalAI, and llama.cpp. Other services may expose an OpenAI-compatible API, but we do not guarantee that every feature works with every one of them. Most of them only offer some modalities (text, image, transcription, speech). You can connect several services at the same time to cover the rest.**

For a comprehensive list of AI providers, see
[all-ai-provider-list](https://github.com/foisalislambd/all-ai-provider-list).
Check the provider's own documentation for the exact base URL to use and the supported modalities.
