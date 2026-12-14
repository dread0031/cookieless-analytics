document.addEventListener("click", function (e) {
     var b = e.target.closest(".ai-tgl");
     if (b) {
       var ex = b.getAttribute("aria-expanded") === "true";
       b.setAttribute("aria-expanded", ex ? "false" : "true");
       var rows = b.closest("table").querySelectorAll("." + b.dataset.ai);
       for (var i = 0; i < rows.length; i++) rows[i].hidden = ex;
       return;
     }
     var m = e.target.closest(".tbl-more");
     if (m) {
       var ex2 = m.getAttribute("aria-expanded") === "true";
       m.setAttribute("aria-expanded", ex2 ? "false" : "true");
       var card = m.closest(".card"), tr = card ? card.querySelectorAll("tr.tbl-extra") : [];
       for (var j = 0; j < tr.length; j++) tr[j].hidden = ex2;
       m.textContent = ex2 ? "Показать все (ещё " + m.dataset.more + ")" : "Свернуть до топ-" + m.dataset.limit;
       return;
     }
     if (e.target.closest('a[href="#anomalies"]')) {
       var ad = document.getElementById("anomalies");
       if (ad) ad.open = true;
     }
     var hr = e.target.closest(".log-hr");
     if (hr) {
       var dayBox = hr.closest(".log-day"), want = hr.getAttribute("data-hr") || "";
       if (!dayBox) return;
       var cur = dayBox.getAttribute("data-active-hr") || "";
       if (want !== "" && cur === want) want = "";
       dayBox.setAttribute("data-active-hr", want);
       dayBox.querySelectorAll(".log-hr").forEach(function (b2) {
         b2.classList.toggle("is-on", (b2.getAttribute("data-hr") || "") === want);
       });
       dayBox.querySelectorAll("tbody tr").forEach(function (tr) {
         tr.hidden = want !== "" && tr.getAttribute("data-hr") !== want;
       });
       return;
     }
   });
   document.addEventListener("input", function (e) {
     var q = e.target; if (!q || q.id !== "destr-q") return;
     var v = q.value.trim().toLowerCase(), wrap = document.getElementById("destr-wrap");
     if (!wrap) return;
     wrap.querySelectorAll(".log-day").forEach(function (dayBox, idx) {
       var hr = v !== "" ? "" : (dayBox.getAttribute("data-active-hr") || "");
       var vis = 0;
       dayBox.querySelectorAll("tbody tr").forEach(function (tr) {
         var mTxt = v === "" || tr.textContent.toLowerCase().indexOf(v) !== -1;
         var mHr = hr === "" || tr.getAttribute("data-hr") === hr;
         tr.hidden = !(mTxt && mHr);
         if (mTxt) vis++;
       });
       dayBox.hidden = v !== "" && vis === 0;
       if (v !== "" && vis > 0) dayBox.open = true;
       else if (v === "") dayBox.open = idx === 0;
     });
   });
