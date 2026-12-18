import "./askMail/styles.css";

const askAction = "plugin.aicomposeplugin_AskMailAction";
const statusAction = "plugin.aicomposeplugin_AskMailStatusAction";

function label(key, fallback) {
  const value = rcmail.get_label(`aicomposeplugin.${key}`);
  return value === `aicomposeplugin.${key}` ? fallback : value;
}

// Messages for the reason codes AskMailAction returns with status "error".
const errorMessages = {
  disabled: [
    "ai_ask_disabled",
    "Ask your mail is turned off. Reload the page; if it stays off, contact your administrator.",
  ],
  not_configured: [
    "ai_ask_not_configured",
    "Ask your mail is not set up correctly. Please contact your administrator.",
  ],
  question_empty: ["ai_ask_question_empty", "Please type a question."],
  question_invalid: [
    "ai_ask_question_invalid",
    "The question contains characters that cannot be used. Please type it again.",
  ],
  question_too_long: [
    "ai_ask_question_too_long",
    "The question is too long. Please use at most 1000 characters.",
  ],
  search_unavailable: [
    "ai_ask_search_unavailable",
    "Mail search is not working right now, so no mail could be checked. Try again later.",
  ],
};

function request(action, data) {
  return new Promise((resolve, reject) => {
    rcmail
      .http_post(action, data)
      .done(resolve)
      // Keep jQuery's status, so a timeout can be told apart from other failures.
      .fail((_xhr, status) => reject({ status }));
  });
}

function createElement(tag, className, content) {
  const element = document.createElement(tag);
  if (className) element.className = className;
  if (content) element.textContent = content;
  return element;
}

function init() {
  if (rcmail.env.aiAskMailEnabled !== true) return;
  const toolbar =
    document.querySelector("#toolbar-menu") ||
    document.querySelector("#layout-content > .header .toolbar") ||
    document.querySelector("#layout-content > .header");
  if (!toolbar || document.getElementById("aic-ask-mail-button")) return;

  const trigger = createElement(
    "button",
    "aic-ask-mail-trigger",
    label("ai_ask_mail", "Ask your mail")
  );
  trigger.id = "aic-ask-mail-button";
  trigger.type = "button";
  trigger.setAttribute("aria-haspopup", "dialog");
  const placement =
    toolbar.tagName === "UL"
      ? createElement("li", "aic-ask-mail-item")
      : toolbar;
  placement.append(trigger);
  if (placement !== toolbar) toolbar.append(placement);

  const backdrop = createElement("div", "aic-ask-backdrop");
  backdrop.hidden = true;
  const dialog = createElement("section", "aic-ask-dialog");
  dialog.setAttribute("role", "dialog");
  dialog.setAttribute("aria-modal", "true");
  dialog.setAttribute("aria-labelledby", "aic-ask-title");
  const heading = createElement("div", "aic-ask-heading");
  const title = createElement("h2", "", label("ai_ask_mail", "Ask your mail"));
  title.id = "aic-ask-title";
  const close = createElement("button", "aic-ask-close", "×");
  close.type = "button";
  close.setAttribute("aria-label", label("ai_ask_close", "Close"));
  heading.append(title, close);
  const description = createElement(
    "p",
    "aic-ask-description",
    label(
      "ai_ask_description",
      "Search your mail and get an answer with sources."
    )
  );
  const form = createElement("form", "aic-ask-form");
  const question = createElement("input", "aic-ask-input");
  question.type = "search";
  question.required = true;
  question.maxLength = 1000;
  question.placeholder = label(
    "ai_ask_placeholder",
    "What do you want to know?"
  );
  question.setAttribute("aria-label", question.placeholder);
  const submit = createElement(
    "button",
    "aic-ask-submit",
    label("ai_ask_submit", "Ask")
  );
  submit.type = "submit";
  form.append(question, submit);
  const progress = createElement("p", "aic-ask-progress");
  progress.setAttribute("role", "status");
  const feedback = createElement("p", "aic-ask-feedback");
  feedback.setAttribute("role", "status");
  feedback.setAttribute("aria-live", "polite");
  const answer = createElement("div", "aic-ask-answer");
  const sourcesSection = createElement("section", "aic-ask-sources-section");
  sourcesSection.hidden = true;
  const sourcesTitle = createElement(
    "h3",
    "aic-ask-sources-title",
    label("ai_ask_sources", "Sources")
  );
  sourcesTitle.id = "aic-ask-sources-title";
  sourcesSection.setAttribute("aria-labelledby", sourcesTitle.id);
  const sources = createElement("ol", "aic-ask-sources");
  sourcesSection.append(sourcesTitle, sources);
  dialog.append(
    heading,
    description,
    form,
    progress,
    feedback,
    answer,
    sourcesSection
  );
  backdrop.append(dialog);
  document.body.append(backdrop);

  function renderIndexUnavailable() {
    progress.textContent = label(
      "ai_ask_index_unavailable",
      "The mail index is unavailable right now, so indexing progress cannot be shown."
    );
  }

  function renderProgress(data) {
    if (data === null) {
      renderIndexUnavailable();
      return;
    }
    if (!data || typeof data !== "object") return;
    const indexed = Number(data.indexed) || 0;
    const skipped = Number(data.skipped) || 0;
    const estimated = Number(data.estimated) || 0;
    if (estimated > 0) {
      progress.textContent = `${label("ai_ask_index_progress", "Indexed messages")}: ${indexed.toLocaleString()} / ${estimated.toLocaleString()}${data.complete ? "" : " …"}`;
    } else {
      progress.textContent = label(
        "ai_ask_index_waiting",
        "Waiting for the mail indexer…"
      );
    }
    if (skipped > 0) {
      progress.textContent += ` · ${label("ai_ask_skipped", "Skipped")}: ${skipped.toLocaleString()}`;
    }
    if (data.error) {
      progress.textContent += ` · ${label("ai_ask_index_error", "Indexer needs attention")}`;
    }
  }

  function renderSources(items, used) {
    sources.replaceChildren();
    sourcesSection.hidden = true;
    if (!Array.isArray(items)) return;
    items.forEach((item) => {
      if (!item || !/^\d+(?:\.\d+)*$/.test(String(item.uid || ""))) return;
      const row = createElement("li", "aic-ask-source");
      const link = createElement(
        "a",
        "",
        `[${item.number}] ${item.subject || label("ai_ask_untitled", "No subject")}`
      );
      // Full URL in a new tab, so the Ask Mail dialog and its answer stay open.
      link.href = new URL(
        rcmail.url("mail/show", { _uid: item.uid, _mbox: item.mailbox }),
        window.location.href
      ).href;
      link.target = "_blank";
      link.rel = "noopener";
      const meta = createElement(
        "small",
        "",
        [item.mailbox, item.filename, item.date].filter(Boolean).join(" · ")
      );
      row.append(link, meta);
      if (item.excerpt) row.append(createElement("p", "", item.excerpt));
      if (Array.isArray(used) && used.includes(item.number)) {
        row.classList.add("aic-ask-cited");
      }
      sources.append(row);
    });
    sourcesSection.hidden = sources.children.length === 0;
  }

  let timer;
  async function loadProgress() {
    try {
      const data = await request(statusAction, {});
      if (data?.status === "success") renderProgress(data.progress);
      else renderIndexUnavailable();
    } catch (_) {
      progress.textContent = label(
        "ai_ask_unavailable",
        "Search is unavailable."
      );
    }
  }
  function hide() {
    backdrop.hidden = true;
    clearInterval(timer);
    trigger.focus();
  }
  // Each question gets a number; a reply for an older number is ignored.
  let currentRequest = 0;
  function clearResult() {
    currentRequest += 1;
    answer.textContent = "";
    sources.replaceChildren();
    sourcesSection.hidden = true;
    feedback.textContent = "";
    submit.disabled = false;
  }
  trigger.addEventListener("click", () => {
    backdrop.hidden = false;
    question.focus();
    // The last question stays visible but selected: typing starts a new one.
    question.select();
    loadProgress();
    clearInterval(timer);
    timer = setInterval(loadProgress, 30000);
  });
  close.addEventListener("click", hide);
  backdrop.addEventListener("click", (event) => {
    if (event.target === backdrop) hide();
  });
  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && !backdrop.hidden) hide();
  });
  // An empty field (deleted text or the field's own "×") clears the old answer.
  question.addEventListener("input", () => {
    if (!question.value.trim()) clearResult();
  });
  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (!question.value.trim()) return;
    clearResult();
    const requestId = currentRequest;
    const isCurrent = () => requestId === currentRequest;
    submit.disabled = true;
    feedback.textContent = label("ai_ask_working", "Searching your mail…");
    // A local Ollama model may first have to load: explain a slow answer instead of looking stuck.
    const slowNote =
      rcmail.env.aiAskMailSlowStart === true
        ? setTimeout(() => {
            if (!isCurrent()) return;
            feedback.textContent = label(
              "ai_ask_slow_start",
              "Still working… The first question after a break can take up to a minute while the local AI model starts."
            );
          }, 10000)
        : null;
    try {
      const data = await request(askAction, {
        question: question.value.trim(),
      });
      if (!isCurrent()) return;
      if (data?.status === "clarify") {
        renderProgress(data.progress);
        renderSources(data.sources, []);
        feedback.textContent = label(
          "ai_ask_clarify",
          "Your question matches several conversations. Please ask again and name the person, company or topic you mean."
        );
      } else if (["success", "empty", "sources"].includes(data?.status)) {
        renderProgress(data.progress);
        answer.textContent = data.answer || "";
        renderSources(data.sources, data.citations);
        feedback.textContent =
          data.status === "sources"
            ? label(
                "ai_ask_answer_unavailable",
                "Answer generation is unavailable; search results are shown below."
              )
            : data.status === "empty" || !data.answer
              ? label(
                  "ai_ask_no_answer",
                  "No supported answer found yet. Try another question or wait for indexing."
                )
              : data.mode === "lexical"
                ? label(
                    "ai_ask_lexical",
                    "Semantic search is unavailable; showing text search results."
                  )
                : "";
      } else if (Object.hasOwn(errorMessages, data?.reason)) {
        feedback.textContent = label(...errorMessages[data.reason]);
      } else {
        throw new Error("Ask Mail failed");
      }
    } catch (error) {
      if (!isCurrent()) return;
      // Roundcube stops browser requests after 180 seconds.
      feedback.textContent =
        error?.status === "timeout"
          ? label(
              "ai_ask_timeout",
              "This took too long. Try a more specific question, for example with a name, company or date."
            )
          : label(
              "ai_ask_unavailable",
              "Search is unavailable. Try again later."
            );
    } finally {
      clearTimeout(slowNote);
      if (isCurrent()) submit.disabled = false;
    }
  });
}

document.addEventListener("DOMContentLoaded", init);
