<style>
.q-menu{position:fixed;inset:0 auto 0 0;width:184px;padding:28px 14px;background:#fff;border-right:1px solid #e5e6ee;overflow:auto;box-sizing:border-box}
.q-menu strong,.q-menu small{display:block;margin:0 10px 20px}
.q-menu small{margin:24px 10px 8px;color:#737681}
.q-menu a{display:block;padding:10px 12px;color:#45475a;text-decoration:none;font-size:14px;border-radius:8px;white-space:nowrap}
.q-menu a:hover{background:#f6f6fb}
.q-menu a[aria-current]{background:#eeecff;color:#5846bb;font-weight:600}
body.q-layout{padding-left:184px}
.q-jumps{display:flex;gap:8px;flex-wrap:wrap;margin:4px 0 20px}
.q-jumps a{padding:5px 11px;border-radius:8px;background:#fff;color:#51479c;border:1px solid #e4e5ee;font-size:13px;text-decoration:none}
.q-jumps a:hover,.q-jumps a:focus-visible{background:#eeecff;border-color:#bcb5ec}
.q-layout [data-panel]{scroll-margin-top:18px}
.q-layout main[hidden]{display:none!important}
.q-workspace{display:block;width:100%;height:100vh;height:100dvh;border:0}
.q-layout main>[hidden]{display:none!important}
@media(max-width:1050px){
body.q-layout{padding-left:0}
.q-workspace{height:calc(100dvh - var(--menu-height,60px))}
.q-menu{position:static;width:100%;display:flex;overflow:auto;padding:8px;border-bottom:1px solid #e5e6ee}
.q-menu strong,.q-menu small{display:none}
}
</style>
<script>
(() => {
    setInterval(() => {
        if (!document.querySelector('.q-workspace, #capacity-box[open]')) location.reload();
    }, 60000);
    const main = document.querySelector('main');
    const menu = document.createElement('div');
    menu.className = 'q-menu';
    menu.setAttribute('role','navigation');
    menu.setAttribute('aria-label','队列导航');
    const title = document.createElement('strong');
    title.textContent = @json(config('conductor.panel_title', 'Conductor'));
    menu.append(title);
    const pages = new Map();
    const groups = [
        ['overview', '运行总览', ['summary','redis']],
        ['analysis', '任务分析', ['latency','events']],
        ['resources', '资源与扩缩容', ['cluster','workers','memory','capacity','idle']]
    ];
    const sections = [
        ['summary','消费概览','吞吐与扩缩容建议'],
        ['latency','端到端 P99','慢任务 P99'],
        ['memory','任务内存','内存分析'],
        ['idle','空闲队列','空闲资源'],
        ['cluster','集群调度','集群调度'],
        ['workers','消费者与容器','消费者与容器'],
        ['capacity','按队列估算','容量估算'],
        ['events','队列事件','队列与 Job'],
        ['redis','Redis 队列','Redis 快照']
    ];
    const toolbar = main.querySelector(':scope > .toolbar');
    if (!toolbar || !main.querySelector('nav h1')) return;
    // 保留原表格、表单与事件绑定。缺少采样的区块不生成空入口。
    const blocks = new Map();
    let current = 'summary';
    for (let el = toolbar.nextElementSibling; el; el = el.nextElementSibling) {
        if (el.matches('script,style')) continue;
        if (el.id === 'memory') current = 'memory';
        if (el.matches('h2')) {
            const section = sections.find(([,prefix]) => el.textContent.trim().startsWith(prefix));
            if (section) current = section[0];
        }
        if (!blocks.has(current)) blocks.set(current, []);
        blocks.get(current).push(el);
    }
    if (!blocks.size) return;
    const targets = new Map();
    for (const [id, title, keys] of groups) {
        const present = keys.filter(key => blocks.has(key));
        if (!present.length) continue;
        const link = document.createElement('a');
        link.href = '#' + id;
        link.textContent = title;
        menu.append(link);
        pages.set(id, link);
        const jumps = document.createElement('div');
        jumps.className = 'q-jumps';
        jumps.dataset.panel = id;
        if (present.length > 1) main.append(jumps);
        for (const key of present) {
            const nodes = blocks.get(key);
            targets.set(key, nodes[0]);
            nodes[0].id ||= key;
            const jump = document.createElement('a');
            jump.href = '#' + key;
            jump.textContent = sections.find(([name]) => name === key)[2];
            jumps.append(jump);
            for (const node of nodes) {
                node.dataset.panel = id;
                main.append(node);
            }
        }
    }
    menu.insertAdjacentHTML('beforeend','<small>任务管理</small>');
    const tools = new Map();
    for (const link of main.querySelectorAll('nav .actions > a')) {
        const id = link.pathname.split('/').pop();
        if (!['ordered','routing','profiles','failed'].includes(id) || link.origin !== location.origin) continue;
        tools.set(id, link.href);
        link.href = '#' + id;
        link.textContent = link.textContent.replace('↗','').trim();
        pages.set(id, link);
        menu.append(link);
    }
    document.body.prepend(menu);
    document.body.classList.add('q-layout');
    let workspace;
    function openTool(id) {
        workspace?.remove();
        workspace = document.createElement('iframe');
        workspace.title = pages.get(id).textContent;
        workspace.className = 'q-workspace';
        workspace.style.setProperty('--menu-height', menu.offsetHeight + 'px');
        workspace.addEventListener('load', () => {
            const doc = workspace?.contentDocument;
            if (!doc) return;
            // 保留各工具自己的表单、分页、路由交互和重试确认，只移除重复导航。
            for (const el of doc.querySelectorAll('main > nav a, main > nav .crumb span, main > a:first-child')) {
                el.hidden = true;
                el.style.display = 'none';
            }
        });
        workspace.src = tools.get(id);
        document.body.append(workspace);
    }
    function show() {
        const hash = location.hash.slice(1);
        const target = targets.get(hash);
        const active = target?.dataset.panel ?? (pages.has(hash) ? hash : pages.keys().next().value);
        for (const [id, link] of pages) {
            if (id === active) link.setAttribute('aria-current','page');
            else link.removeAttribute('aria-current');
        }
        main.hidden = tools.has(active);
        if (main.hidden) {
            openTool(active);
            window.scrollTo(0,0);
            return;
        }
        workspace?.remove();
        workspace = null;
        for (const el of main.querySelectorAll(':scope > [data-panel]')) el.hidden = el.dataset.panel !== active;
        for (const link of main.querySelectorAll('.periods a')) link.hash = target ? hash : active;
        main.querySelector('nav h1').textContent = pages.get(active).textContent;
        if (target) target.scrollIntoView({block:'start'});
        else if (pages.has(hash)) window.scrollTo(0,0);
    }
    window.addEventListener('hashchange', show);
    show();
})();
</script>
