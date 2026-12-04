(() => {
  "use strict";

  const ROLE_NAMES = {
    one: "SERVER", two: "WARRIOR", three: "ARTISAN", four: "SCHOLAR",
    five: "PRIEST", six: "SAGE", seven: "KING"
  };

  const roleKey = text => {
    const m = text.match(/^\s*\\?\[(one|two|three|four|five|six|seven)\\?\]\s*/i);
    return m ? m[1].toLowerCase() : null;
  };

  const cleanAnswer = text =>
    text.replace(/^\s*\\?\[(one|two|three|four|five|six|seven)\\?\]\s*/i, "").trim();

  function init() {
    const main = document.querySelector("main");
    if (!main) return;

    // Remove the obsolete development-only Publisher note from the
    // rendered page. Keep this narrow so normal blockquotes remain untouched.
    [...main.querySelectorAll("blockquote")].forEach(block => {
      if (/^\s*Publisher note:/i.test(block.textContent.trim())) block.remove();
    });

    const quizHeading = [...main.querySelectorAll("h2")]
      .find(h => h.textContent.trim().toLowerCase() === "quiz");
    const resultHeading = [...main.querySelectorAll("h2")]
      .find(h => h.textContent.trim().toLowerCase() === "results");
    const questionHeadings = [...main.querySelectorAll("h3")]
      .filter(h => /^\s*[1-8]\s+(?:of|van)\s+8:/i.test(h.textContent.trim()));

    if (!quizHeading || !resultHeading || questionHeadings.length !== 8) return;

    // First collect result prose before changing the document.
    const resultMap = {};
    let n = resultHeading.nextElementSibling;
    while (n && !n.matches("aside.brain-nav")) {
      if (n.tagName === "H3") {
        const key = Object.keys(ROLE_NAMES).find(k => ROLE_NAMES[k] === n.textContent.trim().toUpperCase());
        if (key) {
          const parts = [];
          let r = n.nextElementSibling;
          while (r && r.tagName !== "H3" && !r.matches("aside.brain-nav")) {
            parts.push(r.outerHTML);
            r = r.nextElementSibling;
          }
          resultMap[key] = parts.join("");
        }
      }
      n = n.nextElementSibling;
    }

    const quiz = document.createElement("section");
    quiz.className = "bwp-quiz";
    quiz.setAttribute("aria-label", "Michael role quiz");

    const intro = document.createElement("section");
    intro.className = "bwp-quiz__panel is-active";
    intro.dataset.quizPanel = "intro";
    intro.innerHTML = `<h2>Quiz</h2>
      <p>Choose the description that appeals to you most.</p>
      <p><strong>No data are collected or stored.</strong></p>
      <button type="button" class="bwp-quiz__start">Start quiz</button>`;
    quiz.append(intro);

    const scores = Object.fromEntries(Object.keys(ROLE_NAMES).map(k => [k, 0]));
    const answerHistory = [];

    questionHeadings.forEach((heading, index) => {
      const stop = index < questionHeadings.length - 1 ? questionHeadings[index + 1] : null;
      const panel = document.createElement("section");
      panel.className = "bwp-quiz__panel";
      panel.dataset.quizPanel = String(index + 1);

      const progress = document.createElement("div");
      progress.className = "bwp-quiz__progress";
      progress.setAttribute("aria-label", `Question ${index + 1} of 8`);
      progress.innerHTML = `<span style="width:${((index + 1) / 8) * 100}%"></span>`;
      panel.append(progress, heading.cloneNode(true));

      // Markdown has wrapped many answers as UL/LI followed by a continuation P.
      // Reconstruct each answer until the next role marker/question.
      let cur = heading.nextElementSibling;
      let current = null;

      const flush = () => {
        if (!current) return;
        const button = document.createElement("button");
        button.type = "button";
        button.className = "bwp-quiz__answer";
        button.dataset.role = current.role;
        button.textContent = current.text.replace(/\s+/g, " ").trim();
        panel.append(button);
        current = null;
      };

      while (cur && cur !== stop && cur !== resultHeading && cur.tagName !== "H2") {
        const next = cur.nextElementSibling;

        if (cur.matches("ul,ol")) {
          [...cur.querySelectorAll(":scope > li")].forEach(li => {
            const key = roleKey(li.textContent);
            if (key) {
              flush();
              current = {role:key, text:cleanAnswer(li.textContent)};
            } else if (current) {
              current.text += " " + li.textContent.trim();
            }
          });
        } else if (cur.tagName === "P" && current) {
          current.text += " " + cur.textContent.trim();
        }
        cur = next;
      }
      flush();
      quiz.append(panel);
    });

    const results = document.createElement("section");
    results.className = "bwp-quiz__panel bwp-quiz__result";
    results.dataset.quizPanel = "result";
    quiz.append(results);

    // Replace the entire static quiz/results range, preserving everything
    // before Quiz and the Brain navigation after Results.
    let remove = quizHeading;
    while (remove && !remove.matches("aside.brain-nav")) {
      const next = remove.nextElementSibling;
      remove.remove();
      remove = next;
    }
    const brainNav = main.querySelector("aside.brain-nav");
    if (brainNav) main.insertBefore(quiz, brainNav);
    else main.append(quiz);

    const panels = [...quiz.querySelectorAll("[data-quiz-panel]")];
    const show = key => {
      panels.forEach(p => p.classList.toggle("is-active", p.dataset.quizPanel === String(key)));
      quiz.scrollIntoView({behavior:"smooth", block:"start"});
    };

    quiz.querySelector(".bwp-quiz__start").addEventListener("click", () => show(1));

    quiz.addEventListener("click", event => {
      const answer = event.target.closest(".bwp-quiz__answer");
      if (answer) {
        scores[answer.dataset.role]++;
        answerHistory.push(answer.dataset.role);
        const q = Number(answer.closest("[data-quiz-panel]").dataset.quizPanel);
        if (q < 8) return show(q + 1);

        const max = Math.max(...Object.values(scores));
        const tied = Object.keys(scores).filter(k => scores[k] === max);

        // Exactly one primary Role is shown. If several Roles share the
        // highest score, the most recently chosen one among those tied
        // Roles wins the tie-break.
        let winner = tied[0];
        for (let i = answerHistory.length - 1; i >= 0; i--) {
          if (tied.includes(answerHistory[i])) {
            winner = answerHistory[i];
            break;
          }
        }

        results.innerHTML =
          `<div class="bwp-quiz__role"><h2>${ROLE_NAMES[winner]}</h2>${resultMap[winner] || ""}</div>` +
          `<button type="button" class="bwp-quiz__restart">Restart quiz</button>`;
        return show("result");
      }

      if (event.target.closest(".bwp-quiz__restart")) {
        Object.keys(scores).forEach(k => scores[k] = 0);
        answerHistory.length = 0;
        results.innerHTML = "";
        show("intro");
      }
    });
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
