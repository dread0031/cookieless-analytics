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
   });
   document.addEventListener("input", function (e) {
     var q = e.target; if (!q || q.id !== "destr-q") return;
     var v = q.value.trim().toLowerCase(), tb = document.getElementById("destr-tbl");
     if (!tb) return;
     tb.querySelectorAll("tbody tr").forEach(function (tr) {
       tr.hidden = v !== "" && tr.textContent.toLowerCase().indexOf(v) === -1;
     });
   });
