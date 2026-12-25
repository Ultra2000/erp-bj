<x-filament-panels::page>
    {{-- Contenu : resources/guide. Tout est déjà dans la page : aucune attente en passant d'une étape à l'autre. --}}
    <div wire:ignore x-data="userGuide(@js($guide), @js('guide-lu-' . auth()->id()))" x-cloak
         @hashchange.window="readHash()" @keydown.window="onKey($event)" class="gd">

        {{-- Bandeau et recherche --}}
        <header class="gd-hero" x-show="view !== 'topic'">
            <p class="gd-hello">Bonjour {{ $firstName }}</p>
            <h1>Que voulez-vous faire ?</h1>
            <label class="gd-search">
                <x-heroicon-o-magnifying-glass />
                <input type="search" x-model="query" x-ref="search" placeholder="Exemple : faire un avoir" aria-label="Chercher dans le guide" autocomplete="off">
            </label>
            <div class="gd-chips" x-show="view === 'home' && !searching">
                <span>Souvent demandé</span>
                <template x-for="id in guide.popular" :key="id">
                    <a :href="'#' + id" x-text="guide.topics[id].title"></a>
                </template>
            </div>
        </header>

        <span x-ref="help" hidden><x-heroicon-o-lifebuoy /></span>

        {{-- Résultats de recherche --}}
        <section x-show="view !== 'topic' && searching" aria-live="polite">
            <h2 x-text="results.length ? (results.length > 1 ? results.length + ' réponses' : '1 réponse') : 'Rien trouvé pour « ' + query.trim() + ' »'"></h2>
            <p class="gd-muted" x-show="!results.length">Essayez un mot plus simple : vente, stock, client, caisse, dépense…</p>
            <div class="gd-list">
                <template x-for="r in results" :key="r.key">
                    <a :href="r.href" class="gd-row" :style="'--c:' + r.color" @click="r.problem !== undefined && openAnswer($event, r.problem)">
                        <span class="gd-ico" x-html="r.icon"></span>
                        <span class="gd-row-text">
                            <strong x-text="r.title"></strong>
                            <small x-text="r.text"></small>
                        </span>
                        <x-heroicon-m-chevron-right class="gd-go" />
                    </a>
                </template>
            </div>
        </section>

        {{-- Accueil --}}
        <div x-show="view === 'home' && !searching" class="gd-stack">
            <section x-show="path">
                <div class="gd-head">
                    <div>
                        <h2>Par où commencer</h2>
                        <p class="gd-muted" x-text="pathDone === path?.topics.length ? 'Parcours terminé, bravo !' : pathDone + ' sur ' + path?.topics.length + ' déjà vus'"></p>
                    </div>
                    <div class="gd-tabs" x-show="guide.paths.length > 1" role="group" aria-label="Choisir un métier">
                        <template x-for="p in guide.paths" :key="p.id">
                            <button type="button" @click="pathId = p.id" :aria-pressed="pathId === p.id" x-text="p.label"></button>
                        </template>
                    </div>
                </div>
                <div class="gd-bar"><i :style="'width:' + (path ? pathDone / path.topics.length * 100 : 0) + '%'"></i></div>
                <ol class="gd-path">
                    <template x-for="(id, i) in path?.topics ?? []" :key="id">
                        <li>
                            <a :href="'#' + id" :class="{ done: isDone(id) }">
                                <b x-show="!isDone(id)" x-text="i + 1"></b>
                                <b x-show="isDone(id)"><x-heroicon-m-check /><span class="sr-only">Déjà vu</span></b>
                                <span x-text="guide.topics[id].title"></span>
                            </a>
                        </li>
                    </template>
                </ol>
            </section>

            <section>
                <h2>Tous les sujets</h2>
                <div class="gd-cards">
                    <template x-for="s in Object.values(guide.sections)" :key="s.id">
                        <a :href="'#rubrique-' + s.id" class="gd-card" :style="'--c:' + s.color">
                            <span class="gd-ico" x-html="s.icon"></span>
                            <strong x-text="s.title"></strong>
                            <small x-text="s.subtitle"></small>
                            <em x-text="count(s.topics.length, 'tutoriel') + (s.videos.length ? ' et ' + count(s.videos.length, 'vidéo') : '')"></em>
                        </a>
                    </template>
                </div>
            </section>

            <section id="gd-problems">
                <h2>Un souci ?</h2>
                <div class="gd-faq">
                    <template x-for="(p, i) in guide.problems" :key="i">
                        <div :class="{ open: openProblem === i }">
                            <button type="button" @click="openProblem = openProblem === i ? null : i" :aria-expanded="openProblem === i">
                                <span x-text="p.q"></span><x-heroicon-m-chevron-down />
                            </button>
                            <div x-show="openProblem === i" class="gd-answer">
                                <p x-text="p.a"></p>
                                <div class="gd-links" x-show="p.topics.length">
                                    <template x-for="id in p.topics" :key="id"><a :href="'#' + id" x-text="guide.topics[id].title"></a></template>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>
            </section>

            <section>
                <h2>Les mots à connaître</h2>
                <dl class="gd-words">
                    <template x-for="[word, text] in Object.entries(guide.words)" :key="word">
                        <div><dt x-text="word"></dt><dd x-text="text"></dd></div>
                    </template>
                </dl>
            </section>
        </div>

        {{-- Une rubrique --}}
        <section x-show="view === 'section' && !searching" :style="'--c:' + (section?.color ?? '#4f46e5')">
            <a href="#" class="gd-back" @click.prevent="go('')"><x-heroicon-m-arrow-left /> Tous les sujets</a>
            <h2 x-text="section?.title"></h2>
            <p class="gd-muted" x-text="section?.subtitle"></p>
            <div class="gd-videos" x-show="section?.videos.length">
                <template x-for="v in section?.videos ?? []" :key="v.id">
                    <figure>
                        <button type="button" x-show="playing !== v.id" @click="playing = v.id" :aria-label="'Lire la vidéo : ' + v.title">
                            <img :src="v.image" alt="" loading="lazy"><i><x-heroicon-s-play /></i><span x-show="v.duration" x-text="v.duration"></span>
                        </button>
                        <template x-if="playing === v.id">
                            <iframe :src="v.embed + '?autoplay=1'" :title="v.title" allow="autoplay; encrypted-media; picture-in-picture" allowfullscreen></iframe>
                        </template>
                        <figcaption><strong x-text="v.title"></strong><small x-show="v.description" x-text="v.description"></small></figcaption>
                    </figure>
                </template>
            </div>
            <div class="gd-list">
                <template x-for="id in section?.topics ?? []" :key="id">
                    <a :href="'#' + id" class="gd-row">
                        <span class="gd-row-text">
                            <strong x-text="guide.topics[id].title"></strong>
                            <small x-text="guide.topics[id].intro"></small>
                        </span>
                        <span class="gd-seen" x-show="isDone(id)"><x-heroicon-m-check /> Vu</span>
                        <span class="gd-count" x-show="!isDone(id)" x-text="count(guide.topics[id].steps.length, 'étape')"></span>
                        <x-heroicon-m-chevron-right class="gd-go" />
                    </a>
                </template>
            </div>
        </section>

        {{-- Un tutoriel, étape par étape --}}
        <template x-if="view === 'topic' && topic">
            <article :style="'--c:' + guide.sections[topic.section].color">
                <a :href="'#rubrique-' + topic.section" class="gd-back"><x-heroicon-m-arrow-left /> <span x-text="guide.sections[topic.section].title"></span></a>
                <div class="gd-head">
                    <div>
                        <h1 class="gd-title" x-text="topic.title"></h1>
                        <p class="gd-muted" x-text="topic.intro"></p>
                    </div>
                    <a x-show="topic.url" :href="topic.url" target="_blank" rel="noopener" class="gd-btn gd-btn-soft">Le faire maintenant <x-heroicon-m-arrow-top-right-on-square /></a>
                </div>
                <p class="gd-tip" x-show="topic.tip"><x-heroicon-o-light-bulb /> <span x-text="topic.tip"></span></p>

                <div class="gd-player">
                    <ol class="gd-steps">
                        <template x-for="(s, i) in topic.steps" :key="topic.id + i">
                            <li>
                                <button type="button" @click="show(i)" :aria-current="step === i && !finished ? 'step' : false" :class="{ past: i < step || finished }">
                                    <b x-text="i + 1"></b><span x-text="s.title"></span>
                                </button>
                            </li>
                        </template>
                    </ol>

                    <div class="gd-stage" x-ref="stage">
                        <div x-show="!finished">
                            <p class="gd-of" x-text="'Étape ' + (step + 1) + ' sur ' + topic.steps.length"></p>
                            <div class="gd-bar gd-bar-mobile"><i :style="'width:' + ((step + 1) / topic.steps.length * 100) + '%'"></i></div>
                            <h2 x-text="current.title"></h2>
                            <p class="gd-text" x-html="format(current.text)"></p>
                            <button type="button" class="gd-shot" @click="zoom = true" aria-label="Agrandir l’image">
                                <img :src="current.image" :width="current.width" :height="current.height" :alt="current.title">
                                <span><x-heroicon-m-magnifying-glass-plus /> Agrandir</span>
                            </button>
                        </div>
                        <div x-show="finished" class="gd-end">
                            <b><x-heroicon-m-check /></b>
                            <h2>Vous savez le faire !</h2>
                            <p class="gd-muted" x-show="topic.url">Le mieux pour retenir : essayez tout de suite.</p>
                            <a x-show="topic.url" :href="topic.url" target="_blank" rel="noopener" class="gd-btn">Le faire maintenant <x-heroicon-m-arrow-top-right-on-square /></a>
                            <div class="gd-links" x-show="next.length">
                                <span>Et ensuite</span>
                                <template x-for="id in next" :key="id"><a :href="'#' + id" x-text="guide.topics[id].title"></a></template>
                            </div>
                        </div>
                        <div class="gd-nav">
                            <button type="button" class="gd-btn gd-btn-plain" @click="previous()" :disabled="step === 0 && !finished"><x-heroicon-m-arrow-left /> Précédent</button>
                            <button type="button" class="gd-btn" x-show="!finished" @click="forward()"><span x-text="step === topic.steps.length - 1 ? 'Terminer' : 'Suivant'"></span> <x-heroicon-m-arrow-right /></button>
                            <button type="button" class="gd-btn gd-btn-plain" x-show="finished" @click="show(0)">Revoir depuis le début</button>
                        </div>
                    </div>
                </div>

                <template x-teleport="body">
                    <div class="gd-zoom" x-show="zoom" x-trap.noscroll="zoom" @click="zoom = false" role="dialog" aria-modal="true" :aria-label="current?.title">
                        <button type="button" aria-label="Fermer l’image"><x-heroicon-m-x-mark /></button>
                        <img :src="current?.image" :alt="current?.title">
                    </div>
                </template>
            </article>
        </template>
    </div>

    <script>
        window.userGuide = (guide, storageKey) => ({
            guide, query: '', view: 'home', topicId: null, sectionId: null, step: 0, finished: false,
            zoom: false, playing: null, openProblem: null, pathId: guide.paths[0]?.id ?? null, done: [],

            init() {
                try { this.done = JSON.parse(localStorage.getItem(storageKey)) || []; } catch { this.done = []; }
                this.readHash();
            },

            // Adresse : #rubrique-caisse, #caisse_vente ou #caisse_vente/3 (partageable, et « retour » fonctionne)
            readHash() {
                const [id, step] = decodeURIComponent(location.hash.slice(1)).split('/');
                const section = id.startsWith('rubrique-') ? id.slice(9) : null;
                const changed = id !== this.lastHash;
                this.lastHash = id;
                this.zoom = false;
                this.playing = null;
                if (this.guide.topics[id]) {
                    this.view = 'topic';
                    this.topicId = id;
                    this.query = '';
                    this.finished = step === 'fin';
                    this.step = this.finished ? this.topic.steps.length - 1 : Math.min(Math.max(parseInt(step) || 1, 1), this.topic.steps.length) - 1;
                    const following = this.topic.steps[this.step + 1];
                    if (following) new Image().src = following.image;
                } else if (this.guide.sections[section]) {
                    this.view = 'section';
                    this.sectionId = section;
                    this.query = '';
                } else {
                    this.view = 'home';
                }
                if (changed) window.scrollTo({ top: 0 });
            },
            go(hash) { location.hash = hash; },
            openAnswer(event, problem) {
                event.preventDefault();
                this.query = '';
                this.view = 'home';
                this.lastHash = '';
                this.go('');
                this.openProblem = problem;
                // L'accueil ne réapparaît qu'à l'image suivante
                setTimeout(() => document.querySelector('.gd-faq > .open')?.scrollIntoView({ block: 'center' }), 100);
            },

            get topic() { return this.guide.topics[this.topicId]; },
            get section() { return this.guide.sections[this.sectionId]; },
            get current() { return this.topic?.steps[this.step]; },
            get path() { return this.guide.paths.find(p => p.id === this.pathId); },
            get pathDone() { return (this.path?.topics ?? []).filter(id => this.isDone(id)).length; },
            get next() {
                const path = this.path?.topics ?? [], list = this.guide.sections[this.topic.section].topics;
                const after = ids => ids.includes(this.topicId) ? ids.slice(ids.indexOf(this.topicId) + 1) : [];
                return [...new Set([...after(path).slice(0, 1), ...after(list)])].slice(0, 3);
            },

            show(i) { this.go(this.topicId + '/' + (i + 1)); this.reveal(); },
            forward() {
                if (this.step < this.topic.steps.length - 1) return this.show(this.step + 1);
                if (!this.isDone(this.topicId)) this.done.push(this.topicId);
                try { localStorage.setItem(storageKey, JSON.stringify(this.done)); } catch {}
                this.go(this.topicId + '/fin');
                this.reveal();
            },
            previous() { this.finished ? this.show(this.step) : this.step > 0 && this.show(this.step - 1); },
            // Sur téléphone, garde le haut de l'étape à l'écran
            reveal() {
                this.$nextTick(() => {
                    const top = this.$refs.stage?.getBoundingClientRect().top;
                    if (top < 0) window.scrollBy({ top: top - 80 });
                });
            },
            onKey(e) {
                if (this.view !== 'topic' || e.ctrlKey || e.altKey || e.metaKey || e.target.closest('input, textarea, select')) return;
                if (e.key === 'Escape') this.zoom = false;
                if (e.key === 'ArrowRight' && !this.finished) this.forward();
                if (e.key === 'ArrowLeft') this.previous();
            },
            isDone(id) { return this.done.includes(id); },
            count(n, word) { return n + ' ' + word + (n > 1 ? 's' : ''); },

            // Les (1), (2) du texte reprennent les pastilles rouges de l'image
            format(text) {
                const safe = text.replace(/&/g, '&amp;').replace(/</g, '&lt;');
                return safe.replace(/\((\d)\)/g, '<b class="gd-dot">$1</b>').replace(/«\s?(.+?)\s?»/g, '<strong>«&nbsp;$1&nbsp;»</strong>');
            },

            plain(text) { return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/œ/g, 'oe').replace(/['’]/g, ' ').toLowerCase(); },
            get searching() { return this.query.trim().length > 1; },
            get results() {
                if (!this.searching) return [];
                const small = ['de', 'du', 'des', 'la', 'le', 'les', 'un', 'une', 'et', 'en', 'au', 'aux', 'je', 'ma', 'mon', 'mes', 'pour', 'sur', 'comment', 'faire', 'est', 'que', 'qui', 'avec', 'dans', 'par'];
                const all = this.plain(this.query).split(/[^a-z0-9]+/).filter(w => w.length > 1);
                const words = all.filter(w => !small.includes(w)).map(w => w.length > 4 ? w.replace(/(er|ez|es|e|s|x)$/, '') : w);
                if (!words.length) return [];
                // Début de mot : « vente » ne doit pas trouver « inventaire »
                const has = (text, w) => (' ' + this.plain(text).replace(/[^a-z0-9]+/g, ' ')).includes(' ' + w);
                const score = (fields) => {
                    let total = 0;
                    for (const w of words) {
                        const hit = fields.find(([text]) => has(text, w));
                        if (!hit) return 0;
                        total += hit[1];
                    }
                    return total;
                };
                const found = [];
                for (const t of Object.values(this.guide.topics)) {
                    const section = this.guide.sections[t.section];
                    const n = score([[t.title, 10], [t.words, 7], [t.intro, 4], [section.title, 2], [t.steps.map(s => s.title + ' ' + s.text).join(' '), 1]]);
                    if (n) found.push({ key: t.id, n, href: '#' + t.id, title: t.title, text: t.intro, icon: section.icon, color: section.color });
                }
                this.guide.problems.forEach((p, i) => {
                    const n = score([[p.q, 8], [p.a, 1]]);
                    if (n) found.push({ key: 'p' + i, n, problem: i, href: '#gd-problems', title: p.q, text: p.a, icon: this.$refs.help.innerHTML, color: '#e11d48' });
                });
                return found.sort((a, b) => b.n - a.n).slice(0, 12);
            },
        });
    </script>

    <style>
        .gd { --c: #4f46e5; color: #0f172a; font-size: 1rem; line-height: 1.55; max-width: 1180px; margin: -1rem auto 0; width: 100%; }
        .gd svg { width: 1.25rem; height: 1.25rem; flex: none; }
        .gd h2 { font-size: 1.3rem; font-weight: 700; letter-spacing: -.01em; line-height: 1.3; text-wrap: balance; }
        .gd a, .gd button { transition: background-color .15s, border-color .15s, color .15s, transform .15s; }
        .gd :is(a, button):focus-visible { outline: 3px solid #a5b4fc; outline-offset: 2px; }
        .gd-muted { color: #475569; }
        .gd-stack { display: grid; gap: 3rem; }
        .gd section > h2 { margin-bottom: 1rem; }
        #gd-problems { scroll-margin-top: 5.5rem; }

        .gd-hero { background: #1e1b4b; color: #fff; border-radius: 1.25rem; padding: clamp(1.75rem, 5vw, 3.25rem) clamp(1.25rem, 5vw, 3.5rem); margin-bottom: 2.5rem; }
        .gd-hello { color: #c7d2fe; }
        .gd-hero h1 { font-size: clamp(1.75rem, 5vw, 2.75rem); font-weight: 800; letter-spacing: -.025em; line-height: 1.1; margin: .25rem 0 1.5rem; }
        .gd-search { display: flex; align-items: center; gap: .75rem; background: #fff; border-radius: .9rem; padding: 0 1.1rem; max-width: 44rem; color: #475569; }
        .gd-search:focus-within { box-shadow: 0 0 0 4px #818cf8; }
        .gd-search input { flex: 1; min-width: 0; border: 0; background: none; padding: 1.05rem 0; font-size: 1.1rem; color: #0f172a; box-shadow: none !important; outline: 0; }
        .gd-search input::placeholder { color: #64748b; }
        .gd-chips { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin-top: 1.1rem; font-size: .9rem; }
        .gd-chips span { color: #c7d2fe; margin-right: .25rem; }
        .gd-chips a { background: #312e81; border-radius: 99px; padding: .4rem .9rem; }
        .gd-chips a:hover { background: #4338ca; }

        .gd-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-end; gap: 1rem; margin-bottom: 1rem; }
        .gd-tabs { display: flex; flex-wrap: wrap; gap: .25rem; background: #e2e8f0; border-radius: .75rem; padding: .25rem; font-size: .9rem; }
        .gd-tabs button { padding: .45rem .9rem; border-radius: .55rem; color: #334155; font-weight: 500; }
        .gd-tabs button[aria-pressed=true] { background: #fff; color: #3730a3; font-weight: 600; }
        .gd-bar { height: .4rem; background: #e2e8f0; border-radius: 99px; overflow: hidden; margin-bottom: 1rem; }
        .gd-bar i { display: block; height: 100%; background: #059669; border-radius: 99px; transition: width .3s; }
        .gd-path { display: grid; grid-template-columns: repeat(auto-fill, minmax(15.5rem, 1fr)); gap: .6rem; }
        .gd-path a { display: flex; align-items: center; gap: .8rem; height: 100%; background: #fff; border: 1px solid #e2e8f0; border-radius: .9rem; padding: .85rem 1rem; font-weight: 600; line-height: 1.35; }
        .gd-path a:hover { border-color: #818cf8; background: #f5f7ff; }
        .gd-path b { display: grid; place-items: center; flex: none; width: 2rem; height: 2rem; border-radius: 50%; background: #e0e7ff; color: #3730a3; font-weight: 700; }
        .gd-path .done b { background: #059669; color: #fff; }
        .gd-path .done { color: #475569; }

        .gd-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(13.75rem, 1fr)); gap: 1rem; }
        .gd-card { display: flex; flex-direction: column; background: #fff; border: 1px solid #e2e8f0; border-radius: 1rem; padding: 1.35rem; }
        .gd-card:hover { border-color: var(--c); transform: translateY(-2px); }
        .gd-card strong { font-size: 1.1rem; margin-top: 1rem; }
        .gd-card small { font-size: .92rem; color: #475569; flex: 1; }
        .gd-card em { font-style: normal; font-size: .88rem; font-weight: 600; color: var(--c); margin-top: .9rem; }
        .gd-ico { display: grid; place-items: center; flex: none; width: 2.75rem; height: 2.75rem; border-radius: .8rem; color: var(--c); background: color-mix(in srgb, var(--c) 11%, #fff); }
        .gd-ico svg { width: 1.5rem; height: 1.5rem; }

        .gd-list { background: #fff; border: 1px solid #e2e8f0; border-radius: 1rem; overflow: hidden; margin-top: 1.25rem; }
        .gd-list:not(:has(a)) { display: none; }
        .gd-row { display: flex; align-items: center; gap: 1rem; padding: 1rem 1.25rem; }
        .gd-row + .gd-row { border-top: 1px solid #e2e8f0; }
        .gd-row:hover { background: #f8fafc; }
        .gd-row-text { flex: 1; min-width: 0; }
        .gd-row strong { display: block; font-weight: 600; }
        .gd-row small { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; font-size: .92rem; color: #475569; }
        .gd-go { color: #94a3b8; }
        .gd-count, .gd-seen { font-size: .88rem; color: #475569; white-space: nowrap; }
        .gd-seen { display: inline-flex; align-items: center; gap: .2rem; color: #047857; font-weight: 600; }

        .gd-faq { background: #fff; border: 1px solid #e2e8f0; border-radius: 1rem; overflow: hidden; }
        .gd-faq > div + div { border-top: 1px solid #e2e8f0; }
        .gd-faq button { display: flex; width: 100%; justify-content: space-between; align-items: center; gap: 1rem; padding: 1rem 1.25rem; text-align: left; font-weight: 600; }
        .gd-faq button:hover { background: #f8fafc; }
        .gd-faq button svg { color: #64748b; transition: transform .2s; }
        .gd-faq .open button svg { transform: rotate(180deg); }
        .gd-answer { padding: 0 1.25rem 1.25rem; color: #334155; max-width: 46rem; }
        .gd-links { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin-top: .9rem; font-size: .92rem; }
        .gd-links a { background: #eef2ff; color: #3730a3; font-weight: 600; border-radius: 99px; padding: .4rem .9rem; }
        .gd-links a:hover { background: #e0e7ff; }
        .gd-links span { color: #475569; }
        .gd-words { display: grid; grid-template-columns: repeat(auto-fill, minmax(17rem, 1fr)); gap: 1.1rem 2rem; }
        .gd-words dt { font-weight: 700; }
        .gd-words dd { color: #475569; font-size: .95rem; }

        .gd-back { display: inline-flex; align-items: center; gap: .4rem; color: #4338ca; font-weight: 600; margin-bottom: 1rem; }
        .gd-back:hover { text-decoration: underline; }
        .gd section > .gd-back + h2 { font-size: 1.75rem; margin-bottom: .15rem; }
        .gd-videos { display: grid; grid-template-columns: repeat(auto-fill, minmax(17rem, 1fr)); gap: 1.25rem; margin-top: 1.5rem; }
        .gd-videos button { position: relative; display: block; width: 100%; aspect-ratio: 16/9; border-radius: .9rem; overflow: hidden; background: #1e293b; }
        .gd-videos img { width: 100%; height: 100%; object-fit: cover; }
        .gd-videos i { position: absolute; inset: 0; margin: auto; display: grid; place-items: center; width: 3.5rem; height: 3.5rem; border-radius: 50%; background: #fff; color: #4338ca; }
        .gd-videos button span { position: absolute; right: .5rem; bottom: .5rem; background: rgb(15 23 42 / .85); color: #fff; font-size: .85rem; border-radius: .35rem; padding: .1rem .45rem; }
        .gd-videos iframe { width: 100%; aspect-ratio: 16/9; border: 0; border-radius: .9rem; }
        .gd-videos figcaption { margin-top: .6rem; }
        .gd-videos small { display: block; font-size: .92rem; color: #475569; }

        .gd-title { font-size: clamp(1.5rem, 4vw, 2.1rem); font-weight: 800; letter-spacing: -.02em; line-height: 1.15; text-wrap: balance; }
        .gd-btn { display: inline-flex; align-items: center; justify-content: center; gap: .5rem; background: #4338ca; color: #fff; font-weight: 600; border-radius: .75rem; padding: .7rem 1.2rem; }
        .gd-btn:hover { background: #3730a3; }
        .gd-btn-soft { background: #e0e7ff; color: #3730a3; }
        .gd-btn-soft:hover { background: #c7d2fe; }
        .gd-btn-plain { background: none; color: #334155; border: 1px solid #cbd5e1; }
        .gd-btn-plain:hover { background: #f1f5f9; }
        .gd-btn:disabled { opacity: .4; pointer-events: none; }
        .gd-tip { display: flex; gap: .7rem; background: #fffbeb; border: 1px solid #fde68a; color: #713f12; border-radius: .9rem; padding: .85rem 1.1rem; margin-bottom: 1.25rem; }
        .gd-tip svg { margin-top: .15rem; color: #b45309; }

        .gd-player { display: grid; grid-template-columns: 17rem minmax(0, 1fr); gap: 1.5rem; align-items: start; }
        .gd-steps { position: sticky; top: 5.5rem; }
        .gd-steps button { display: flex; align-items: center; gap: .75rem; width: 100%; text-align: left; padding: .55rem .7rem; border-radius: .75rem; color: #475569; line-height: 1.35; font-size: .95rem; }
        .gd-steps button:hover { background: #e9eef5; }
        .gd-steps b { display: grid; place-items: center; flex: none; width: 1.75rem; height: 1.75rem; border-radius: 50%; border: 2px solid #cbd5e1; font-size: .85rem; }
        .gd-steps .past b { background: #d1fae5; border-color: #d1fae5; color: #065f46; }
        .gd-steps [aria-current=step] { background: #fff; color: #0f172a; font-weight: 600; }
        .gd-steps [aria-current=step] b { background: #4338ca; border-color: #4338ca; color: #fff; }
        .gd-stage { background: #fff; border: 1px solid #e2e8f0; border-radius: 1.1rem; padding: clamp(1rem, 3vw, 1.75rem); scroll-margin-top: 5rem; }
        .gd-of { color: #475569; font-size: .92rem; }
        .gd-stage h2 { font-size: 1.4rem; }
        .gd-text { font-size: 1.05rem; line-height: 1.7; color: #334155; max-width: 46rem; margin: .35rem 0 1.25rem; }
        .gd-text strong { color: #0f172a; font-weight: 600; }
        .gd-dot { display: inline-grid; place-items: center; width: 1.45rem; height: 1.45rem; border-radius: 50%; background: #e11d48; color: #fff; font-size: .85rem; line-height: 1; vertical-align: .05em; }
        .gd-shot { position: relative; display: block; width: 100%; background: #eef2f7; border-radius: .9rem; padding: clamp(.4rem, 2vw, 1.1rem); cursor: zoom-in; }
        .gd-shot img { display: block; margin: 0 auto; width: auto; height: auto; max-width: 100%; max-height: 62vh; border-radius: .5rem; border: 1px solid #dbe2ea; }
        .gd-shot span { position: absolute; right: .75rem; bottom: .75rem; display: inline-flex; align-items: center; gap: .3rem; background: rgb(15 23 42 / .82); color: #fff; font-size: .85rem; border-radius: .5rem; padding: .3rem .6rem; }
        .gd-nav { display: flex; justify-content: space-between; gap: .75rem; margin-top: 1.25rem; }
        .gd-end { text-align: center; padding: 2.5rem 1rem 1.5rem; display: grid; justify-items: center; gap: .75rem; }
        .gd-end > b { display: grid; place-items: center; width: 4rem; height: 4rem; border-radius: 50%; background: #059669; color: #fff; }
        .gd-end > b svg { width: 2.25rem; height: 2.25rem; }
        .gd-end .gd-links { justify-content: center; margin-top: 1rem; }
        .gd-bar-mobile { display: none; }

        .gd-zoom { position: fixed; inset: 0; z-index: 70; display: grid; place-items: center; overflow: auto; background: rgb(15 23 42 / .88); padding: 3.5rem 1rem 1rem; cursor: zoom-out; }
        .gd-zoom img { max-width: 100%; border-radius: .6rem; background: #fff; }
        .gd-zoom button { position: fixed; top: .75rem; right: .75rem; display: grid; place-items: center; width: 2.75rem; height: 2.75rem; border-radius: 50%; background: #fff; color: #0f172a; }
        .gd-zoom button svg { width: 1.5rem; height: 1.5rem; }

        @media (max-width: 900px) {
            .gd-player { grid-template-columns: minmax(0, 1fr); }
            .gd-steps { display: none; }
            .gd-bar-mobile { display: block; margin: .4rem 0 1rem; }
            .gd-head .gd-btn { width: 100%; }
            .gd-nav .gd-btn { flex: 1; padding-inline: .6rem; }
            .gd-count { display: none; }
            /* Au doigt, l'image agrandie garde une taille lisible et se fait défiler */
            .gd-zoom { place-items: center start; }
            .gd-zoom img { max-width: none; width: max(100%, 56rem); }
        }
        @media (prefers-reduced-motion: reduce) { .gd *, .gd-bar i { transition: none !important; } }
    </style>
</x-filament-panels::page>
