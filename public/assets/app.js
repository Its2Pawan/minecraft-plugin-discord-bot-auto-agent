/* Its2Pawan AI Builder — vanilla JS */
(function(){
"use strict";
/* Theme: default pure black, toggle black <-> dark-grey, localStorage */
var KEY="its2pawan-theme";
function applyTheme(t){document.documentElement.setAttribute("data-theme",t==="dark-grey"?"dark-grey":"black");
  document.querySelectorAll("[data-theme-toggle],.theme-toggle").forEach(function(b){
    b.setAttribute("aria-label",t==="dark-grey"?"Switch to pure black theme":"Switch to dark grey theme");
    if(b.dataset.label!==undefined||b.textContent.trim())b.textContent=t==="dark-grey"?"◐ Black":"◑ Grey";});}
try{applyTheme(localStorage.getItem(KEY)||"black");}catch(e){applyTheme("black");}
document.addEventListener("DOMContentLoaded",function(){
  try{applyTheme(localStorage.getItem(KEY)||"black");}catch(e){}
  document.querySelectorAll("[data-theme-toggle],.theme-toggle").forEach(function(b){
    b.addEventListener("click",function(){
      var next=document.documentElement.getAttribute("data-theme")==="dark-grey"?"black":"dark-grey";
      applyTheme(next); try{localStorage.setItem(KEY,next);}catch(e){}});});

  /* Theme toggle button (inject if layout has none) */
  if(!document.querySelector("[data-theme-toggle],.theme-toggle")){
    var host=document.querySelector(".site-nav,.nav-links,.site-header .container");
    if(host){var tb=document.createElement("button");tb.type="button";
      tb.className="theme-toggle";tb.setAttribute("data-theme-toggle","");tb.textContent="\u25d1 Grey";
      host.appendChild(tb);
      tb.addEventListener("click",function(){
        var next=document.documentElement.getAttribute("data-theme")==="dark-grey"?"black":"dark-grey";
        applyTheme(next);try{localStorage.setItem(KEY,next);}catch(e){}});}}
  /* Mobile nav */
  var toggle=document.querySelector(".nav-toggle,[data-nav-toggle]"),links=document.querySelector(".nav-links,.site-nav,#site-nav");
  if(toggle&&links){
    if(!toggle.getAttribute("aria-label"))toggle.setAttribute("aria-label","Toggle navigation");
    toggle.setAttribute("aria-expanded","false");
    toggle.addEventListener("click",function(){
      var open=links.classList.toggle("open");
      toggle.setAttribute("aria-expanded",String(open));});
    links.querySelectorAll("a").forEach(function(a){a.addEventListener("click",function(){
      links.classList.remove("open");toggle.setAttribute("aria-expanded","false");});});
    document.addEventListener("click",function(e){
      if(links.classList.contains("open")&&!e.target.closest(".site-header")){
        links.classList.remove("open");toggle.setAttribute("aria-expanded","false");}});
  }

  /* FAQ smooth: close siblings in same .faq */
  document.querySelectorAll(".faq details").forEach(function(d){
    d.addEventListener("toggle",function(){
      if(d.open){var p=d.closest(".faq");
        if(p)p.querySelectorAll("details[open]").forEach(function(o){if(o!==d)o.open=false;});}});});

  /* Type-card select -> sync hidden input / select */
  document.querySelectorAll(".type-cards").forEach(function(group){
    var cards=group.querySelectorAll(".type-card");
    var targetId=group.getAttribute("data-target");
    var target=targetId?document.getElementById(targetId):
      (group.closest("form")||document).querySelector('input[type="hidden"][name="type"],select[name="type"],input[name="project_type"],select[name="project_type"]');
    function select(card){
      cards.forEach(function(c){c.classList.remove("selected","active");c.setAttribute("aria-checked","false");});
      card.classList.add("selected","active");card.setAttribute("aria-checked","true");
      var v=card.getAttribute("data-value")||card.getAttribute("data-type")||"";
      if(target&&v){target.value=v;target.dispatchEvent(new Event("change",{bubbles:true}));}}
    cards.forEach(function(card){
      card.setAttribute("role","radio");card.setAttribute("tabindex","0");
      if(target&&target.value&&(card.getAttribute("data-value")===target.value||card.getAttribute("data-type")===target.value))select(card);
      card.addEventListener("click",function(){select(card);});
      card.addEventListener("keydown",function(e){
        if(e.key==="Enter"||e.key===" "){e.preventDefault();select(card);}});});
    if(target&&target.tagName==="SELECT")target.addEventListener("change",function(){
      cards.forEach(function(c){if(c.getAttribute("data-value")===target.value)select(c);});});
  });

  /* Editor: Tab inserts spaces, Ctrl/Cmd+S submits form */
  document.querySelectorAll("textarea.editor,.editor textarea,textarea[data-editor]").forEach(function(ed){
    ed.addEventListener("keydown",function(e){
      if(e.key==="Tab"){e.preventDefault();
        var s=ed.selectionStart,en=ed.selectionEnd;
        ed.setRangeText("  ",s,en,"end");
        ed.dispatchEvent(new Event("input",{bubbles:true}));}
      if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==="s"){e.preventDefault();
        var form=ed.closest("form");
        if(form){if(form.requestSubmit)form.requestSubmit();else form.submit();}}});});

  /* Tabs (editor/preview) */
  document.querySelectorAll("[data-tabs]").forEach(function(wrap){
    var tabs=wrap.querySelectorAll(".tab,[data-tab]"),panels=wrap.querySelectorAll(".tab-panel,[data-panel]");
    tabs.forEach(function(tab){tab.addEventListener("click",function(){
      var id=tab.getAttribute("data-tab")||tab.getAttribute("href")?.replace("#","");
      tabs.forEach(function(t){t.classList.toggle("active",t===tab);});
      panels.forEach(function(p){p.classList.toggle("active",
        p.id===id||p.getAttribute("data-panel")===id);});});});
  });

  /* Confirm forms/buttons */
  document.querySelectorAll("form[data-confirm]").forEach(function(f){
    f.addEventListener("submit",function(e){
      if(!window.confirm(f.getAttribute("data-confirm")||"Are you sure?"))e.preventDefault();});});
  document.querySelectorAll("[data-confirm]:not(form)").forEach(function(el){
    el.addEventListener("click",function(e){
      if(!window.confirm(el.getAttribute("data-confirm")||"Are you sure?"))e.preventDefault();});});

  /* Copy buttons */
  document.querySelectorAll("[data-copy]").forEach(function(btn){
    btn.addEventListener("click",function(){
      var sel=btn.getAttribute("data-copy"),text=sel;
      var el=sel&&document.querySelector(sel);
      if(el)text=("value"in el?el.value:el.textContent).trim();
      function done(){var old=btn.textContent;btn.textContent="Copied ✓";
        setTimeout(function(){btn.textContent=old;},1600);}
      if(navigator.clipboard&&navigator.clipboard.writeText)
        navigator.clipboard.writeText(text).then(done).catch(function(){fallback();});
      else fallback();
      function fallback(){var ta=document.createElement("textarea");ta.value=text;
        ta.style.position="fixed";ta.style.opacity="0";document.body.appendChild(ta);
        ta.select();try{document.execCommand("copy");done();}catch(e){}ta.remove();}
    });});

  /* Button loading on submit (opt-in: data-loading) */
  document.querySelectorAll("form[data-loading]").forEach(function(f){
    f.addEventListener("submit",function(){
      var b=f.querySelector('[type="submit"],button:not([type])');
      if(b){b.classList.add("is-loading");b.disabled=true;}});});

  /* Current year */
  document.querySelectorAll("[data-year],.current-year").forEach(function(el){
    el.textContent=String(new Date().getFullYear());});
});
})();
