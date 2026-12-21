<style>
main { max-width: 1760px; padding-inline: clamp(14px, 2.6vw, 44px); }
main h2 { margin-top: 32px; margin-bottom: 14px; }
main h3 { margin: 24px 0 12px; }
main section:has(> table) {
    max-width: 100%;
    max-height: 68vh;
    overflow: auto;
    overscroll-behavior-inline: contain;
    scrollbar-color: #c9cad5 transparent;
    margin-bottom: 20px;
}
main table {
    width: max-content;
    min-width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    font-variant-numeric: tabular-nums;
}
main table :is(th, td) {
    padding: 15px 18px;
    white-space: nowrap;
    line-height: 1.55;
    vertical-align: middle;
}
main table thead { position: sticky; top: 0; z-index: 3; }
main table th { background: #f7f8fb; color: #565967; font-weight: 600; }
main table th[colspan] { background: #f1f2f7; }
main table th[colspan], main table:has(th[rowspan]) td:is(:nth-child(8), :nth-child(12), :nth-child(16), :nth-child(18)) {
    border-left: 1px solid #e8e9ef;
}
main table td:first-child {
    max-width: none;
    white-space: nowrap;
    overflow-wrap: normal;
}
main table td small { display: block; margin-top: 4px; }
main table tbody tr:hover td { background: #f8f8ff; }
main table tr[data-job] td:has(details) {
    width: auto;
    white-space: normal;
    overflow-wrap: anywhere;
}
main table td details { width: min(640px, 65vw); }
main table td details summary { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
@media (min-width: 901px) {
    main table:not(:has(tr[data-job] details)) thead tr:first-child th:first-child,
    main table:not(:has(tr[data-job] details)) tbody td:first-child:not([colspan]) {
        position: sticky;
        left: 0;
        z-index: 1;
        box-shadow: 1px 0 #e7e8ee, 5px 0 9px -7px #29274633;
    }
    main table tbody td:first-child { background: white; }
    main table td:first-child[title], main table .job-name {
        max-width: min(36vw, 520px);
        text-overflow: ellipsis;
        overflow: hidden;
    }
}
@media (max-width: 900px) {
    main table :is(th, td) { padding: 12px 14px; }
    main table :is(td, th):first-child { position: static; }
}
</style>
