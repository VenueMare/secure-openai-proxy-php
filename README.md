# Secure, Resilient OpenAI API Proxy (PHP)

This repository contains a production-ready, secure PHP proxy designed to be placed between a client application (like an iOS or macOS app) and the OpenAI API.

Its primary purpose is to **protect API keys** from being exposed in client-side code while adding critical **business logic, security, and resilience** at the server level. This proxy was developed to support a commercial, multi-platform app (Venueflux) built with SwiftUI.

---

## 🚀 Key Features

* **100% Secure Key Management:** The OpenAI API key never leaves the server. It is injected via environment variables (`getenv`), not hard-coded.
* **Token Authentication:** Protects the proxy itself from unauthorized use via a simple, hash-based secret token (`?t=...`).
* **Resilient Fallback Logic:** Automatically retries a failed request with a fallback model. For example, if a request for `o4` (alias for a high-tier model) fails with `model_not_found`, the proxy automatically retries the request using `gpt-4o` to ensure the user still gets a response.
* **Model Allow-Listing & Aliasing:** Provides a central, server-side allow-list to control which models the app can access. This prevents misuse and allows for model management (e.g., aliasing `"gpt-4.5"` to `"o4"`) without updating the app.
* **Dynamic Endpoint Routing:** Intelligently routes requests to the correct OpenAI endpoint (`/v1/chat/completions` or `/v1/responses`) based on the request payload, ensuring compatibility with different API structures.
* **Secure & Lightweight:** Built in pure PHP with no external dependencies. Uses standard cURL and secure practices (`hash_equals` for token comparison).

## 💡 Why use a Proxy?

In modern app development, especially when dealing with paid APIs, embedding API keys directly into a client app (iOS, macOS, web) is a significant security risk. A proxy like this is the industry-best-practice solution.

This implementation goes a step further by adding **business logic** (model fallbacks, aliasing) that makes the client application "smarter" and more resilient without requiring a new app deployment.

## 🛠️ Technical Details

* **Language:** PHP (compatible with 7.4+)
* **Dependencies:** None (uses standard `curl` and `json` extensions)
* **Security:** Uses `hash_equals()` for timing-attack-resistant token comparison.
* **Key Loading:** Loads `OPENAI_API_KEY` from environment variables or a local `.key` file (not included in repo).
