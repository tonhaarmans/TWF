(() => {
  "use strict";
  const MSG="bwp-field-message", ERR="has-error";

  function prepareHoneypot(form){
    // `website` is BWP's reserved honeypot field, not user content. Browsers and
    // password managers may autofill semantically named hidden/off-screen fields.
    // Keep the server-side trap for direct/non-browser POSTs, but make normal
    // browser submissions immune to autofill false positives.
    form.querySelectorAll('input[name="website"]').forEach(field => {
      field.setAttribute("autocomplete","off");
      field.setAttribute("tabindex","-1");
      field.setAttribute("aria-hidden","true");
      field.value="";
    });
  }

  function isBwpForm(form){
    return form instanceof HTMLFormElement &&
      (form.closest(".bwp-form-block") || form.closest(".rp-generic-form") || form.hasAttribute("data-bwp-submit"));
  }

  function enableBwpValidation(){
    document.querySelectorAll(".bwp-form-block form, .rp-generic-form form, form[data-bwp-submit]").forEach(form => {
      // Once BWP validation is active, suppress browser-specific popup bubbles.
      // Constraint validation still works via checkValidity().
      form.noValidate=true;
      form.dataset.bwpValidation="active";
      prepareHoneypot(form);
    });
  }


  function messageNode(field){
    const current=field.getAttribute("aria-describedby");
    if(current){
      const n=document.getElementById(current);
      if(n && n.classList.contains(MSG)) return n;
    }
    const id=`${field.id || field.name || "field"}-message-${Math.random().toString(36).slice(2,8)}`;
    const n=document.createElement("small");
    n.id=id; n.className=MSG; n.hidden=true; n.setAttribute("role","alert");
    field.insertAdjacentElement("afterend",n);
    field.setAttribute("aria-describedby",id);
    return n;
  }

  function fieldMessage(field){
    if(field.validity.valueMissing) return field.dataset.requiredMessage || "Please fill in this field.";
    if(!field.validity.valid) return field.dataset.invalidMessage || field.validationMessage || "Please check this value.";
    return "";
  }

  function clear(field){
    field.classList.remove(ERR);
    field.removeAttribute("aria-invalid");
    const id=field.getAttribute("aria-describedby");
    const n=id ? document.getElementById(id) : null;
    if(n && n.classList.contains(MSG)){ n.textContent=""; n.hidden=true; }
  }

  function show(field){
    const msg=fieldMessage(field);
    if(!msg){ clear(field); return true; }
    const n=messageNode(field);
    n.textContent=msg; n.hidden=false;
    field.classList.add(ERR);
    field.setAttribute("aria-invalid","true");
    return false;
  }

  function validate(form){
    const fields=[...form.querySelectorAll("input,textarea,select")].filter(f =>
      !f.disabled && !["hidden","submit","reset","button"].includes(f.type)
    );
    let first=null;
    fields.forEach(f => {
      if(!f.checkValidity()){ if(!first) first=f; show(f); } else clear(f);
    });
    if(first){
      first.focus({preventScroll:true});
      first.scrollIntoView({behavior:"smooth",block:"center"});
      return false;
    }
    return true;
  }

  document.addEventListener("invalid", e => {
    const f=e.target;
    const form=f instanceof HTMLElement ? f.closest("form") : null;
    if(!(f instanceof HTMLElement) || !isBwpForm(form)) return;
    e.preventDefault(); show(f);
  }, true);

  ["input","change"].forEach(type => document.addEventListener(type,e => {
    const f=e.target;
    const form=f instanceof HTMLElement ? f.closest("form") : null;
    if(!(f instanceof HTMLElement) || !isBwpForm(form) || !f.classList.contains(ERR)) return;
    f.checkValidity() ? clear(f) : show(f);
  }));

  function statusNode(form){
    let node=form.querySelector(":scope > .bwp-form-status");
    if(node) return node;
    node=document.createElement("div");
    node.className="bwp-form-status";
    node.setAttribute("role","status");
    node.setAttribute("aria-live","polite");
    node.hidden=true;
    form.append(node);
    return node;
  }

  function setStatus(form,type,message){
    const node=statusNode(form);
    node.className=`bwp-form-status is-${type}`;
    node.textContent=message || "";
    node.hidden=!message;
  }

  function setSubmitting(form,active){
    const submitters=[...form.querySelectorAll('button[type="submit"],input[type="submit"]')];
    submitters.forEach(button => {
      if(active){
        if(!button.dataset.bwpOriginalLabel){
          button.dataset.bwpOriginalLabel=button.tagName==="INPUT" ? button.value : button.textContent;
        }
        button.disabled=true;
        if(button.tagName==="INPUT") button.value=button.dataset.sendingLabel || "Sending…";
        else button.textContent=button.dataset.sendingLabel || "Sending…";
      }else{
        button.disabled=false;
        const original=button.dataset.bwpOriginalLabel;
        if(original){
          if(button.tagName==="INPUT") button.value=original;
          else button.textContent=original;
        }
      }
    });
    form.setAttribute("aria-busy",active ? "true" : "false");
  }

  async function submitEnhanced(form){
    // Honeypot fields are submitted to the real handler. BWP never fabricates
    // success client-side: only the handler's actual response can confirm success.
    const action=(form.getAttribute("action") || "").trim();
    const method=(form.getAttribute("method") || "post").toUpperCase();

    // Generic production handler contract: an enhanced form must point at an
    // explicit HTTP(S) endpoint. Relative URLs remain valid for same-origin
    // handlers; external endpoints must use HTTPS on a public HTTPS site.
    if(!action){
      setStatus(form,"error","This form has no submission endpoint configured.");
      return;
    }

    let endpoint;
    try{ endpoint=new URL(action,location.href); }
    catch(_){
      setStatus(form,"error","This form has an invalid submission endpoint.");
      return;
    }

    if(location.protocol==="https:" && endpoint.protocol==="http:"){
      setStatus(form,"error","This form endpoint is not secure (HTTPS required).");
      return;
    }

    setStatus(form,"info",form.dataset.sendingMessage || "Sending…");
    setSubmitting(form,true);

    try{
      const sameOrigin=endpoint.origin===location.origin;
      const options={
        method,
        headers:{"Accept":"application/json"},
        credentials:sameOrigin ? "same-origin" : "omit"
      };

      if(method==="GET"){
        const query=new URLSearchParams(new FormData(form));
        query.forEach((value,key) => endpoint.searchParams.append(key,value));
      }else{
        options.body=new FormData(form);
      }

      const response=await fetch(endpoint.toString(),options);

      let payload=null;
      try{ payload=await response.json(); }catch(_){}

      if(!response.ok || (payload && payload.ok===false)){
        const message=(payload && payload.message) ||
          form.dataset.errorMessage ||
          "Sorry, your message could not be sent. Please try again.";
        setStatus(form,"error",message);
        return;
      }

      const successUrl=(form.dataset.success || "").trim();
      const successMessage=(payload && payload.message && !successUrl)
        ? payload.message
        : (form.dataset.successMessage || "Thank you. Your message has been sent.");

      if(successUrl){
        location.assign(successUrl);
        return;
      }

      setStatus(form,"success",successMessage);
      form.reset();
      form.querySelectorAll(`.${ERR}`).forEach(clear);
    }catch(_){
      setStatus(
        form,
        "error",
        form.dataset.errorMessage || "Sorry, your message could not be sent. Please try again."
      );
    }finally{
      setSubmitting(form,false);
    }
  }

  document.addEventListener("submit", e => {
    const form=e.target;
    if(!isBwpForm(form)) return;

    // Autofill can run after DOMContentLoaded, so sanitize the reserved honeypot
    // once more at the actual user submission boundary.
    prepareHoneypot(form);

    if(!validate(form)){
      e.preventDefault();
      return;
    }

    const mode=(form.dataset.bwpSubmit || "native").toLowerCase();
    if(mode!=="fetch") return;

    e.preventDefault();
    submitEnhanced(form);
  });
  if(document.readyState==="loading") document.addEventListener("DOMContentLoaded", enableBwpValidation);
  else enableBwpValidation();
})();

  // Public Reader Reflections from a privacy-safe static snapshot.
  (function initApprovedReaderReflections() {
    // The Reader Reflections markup contract is the form itself.
    // Do not require a wrapper class: migrated/existing themes may not have one.
    const form = document.querySelector("form.reader-reflections-form");
    if (!form) return;
    const section = form.parentElement || document.body;

    const normalize = (value) => {
      let p = String(value || "").split("?")[0].split("#")[0];
      if (!p.startsWith("/")) p = "/" + p;
      if (p !== "/") p = p.replace(/\/+$/, "");
      return p || "/";
    };
    const currentPath = normalize(window.location.pathname);

    fetch("/data/reader-reflections.json", { credentials: "same-origin", cache: "no-store" })
      .then((response) => {
        if (!response.ok) throw new Error("snapshot unavailable");
        return response.json();
      })
      .then((data) => {
        const rows = Array.isArray(data && data.reflections) ? data.reflections : [];
        const matching = rows.filter((row) => normalize(row.page_url || "") === currentPath);
        if (!matching.length) return;

        const block = document.createElement("section");
        block.className = "reader-reflections-published";
        block.setAttribute("aria-labelledby", "reader-reflections-published-title");
        const heading = document.createElement("h2");
        heading.id = "reader-reflections-published-title";
        heading.textContent = "Reader Reflections";
        block.appendChild(heading);

        const list = document.createElement("div");
        list.className = "reader-reflections-published-list";
        matching.forEach((row) => {
          const article = document.createElement("article");
          article.className = "reader-reflection-published";
          const quote = document.createElement("blockquote");
          quote.className = "reader-reflection-published-text";
          quote.textContent = String(row.reflection || "");
          article.appendChild(quote);
          const name = String(row.name || "").trim();
          if (name) {
            const by = document.createElement("p");
            by.className = "reader-reflection-published-by";
            by.textContent = "— " + name;
            article.appendChild(by);
          }
          list.appendChild(article);
        });
        block.appendChild(list);
        // Insert immediately before the actual Reader Reflections form.
        // This works regardless of the surrounding theme/container markup.
        form.parentNode.insertBefore(block, form);
      })
      .catch(() => { /* Missing snapshot must never break the form. */ });
  })();

