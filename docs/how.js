{
const root = document.getElementById('how-app');
const RISKS = [
  {id: 'hammer', step: 'refuse', ask: 'What if a user keeps hitting the button?', answer: 'At the daily limit the call is refused before it’s sent, so it costs you nothing.', limit: 'It counts finished calls. Calls started at the same moment can each take the last free slot.', test: ['Feature/CapOnlyGateTest.php', 'lets a refused tracked call never run or be recorded']},
  {id: 'useless', step: 'record', ask: 'What if the answer is no good?', answer: 'It’s still saved with its cost, because the provider bills it anyway. It doesn’t use up the daily limit.', limit: 'Your app decides that a reply is no good. The tracker can’t judge it.', test: ['Feature/TrackerTest.php', 'records the tokens of a reply it could not use']},
  {id: 'down', step: 'record', ask: 'What if the provider is down?', answer: 'The call is saved as failed, and your app gets the original error.', limit: 'It doesn’t try the call again for you.', test: ['Feature/TrackerTest.php', 'voids a tracked call that throws and rethrows the exception']},
  {id: 'unrecorded', step: 'record', ask: 'What if saving the call fails?', answer: 'The error is reported and your app carries on with the reply.', limit: 'That call has no row. The daily comparison is there to show gaps like this one.', test: ['Feature/TrackerTest.php', 'reports a recording failure instead of throwing it']},
  {id: 'unpriced', step: 'record', ask: 'What if a model has no price yet?', answer: 'The call is saved with its tokens and marked as unpriced, so you can find it.', limit: 'Its cost stays empty, also after you add the price.', test: ['Feature/TrackerTest.php', 'records an unpriced model, flags it and leaves its cost null']},
  {id: 'prices', step: 'record', ask: 'What if the provider changes its prices?', answer: 'Each call keeps the price it was made at, so old costs don’t move.', limit: 'You keep the price list in your config up to date.', test: ['Feature/TrackerTest.php', 'stores the prices at call time and the cost']},
  {id: 'gap', step: 'compare', ask: 'What if my numbers don’t match theirs?', answer: 'The daily check names the model and fails, so your scheduler can warn you.', limit: 'It covers OpenAI and Anthropic, and needs an admin key.', test: ['Feature/ReconcileTest.php', 'fails on a model only one side knows']},
  {id: 'charging', step: 'record', ask: 'What if my charging code fails?', answer: 'The user still gets the reply. The call is marked, and a retry runs your code again with the same id.', limit: 'Schedule the retry command, so marked calls don’t wait for you.', test: ['Feature/SettlementTest.php', 'returns the reply when the gate throws in settle, and marks and announces the failure']},
];
const NEEDS = [
  {id: 'cost', step: 'record', ask: 'What does each AI call cost me?', answer: 'Every call gets a row with its tokens, its cost at list price, who asked and what it was for.'},
  {id: 'cap', step: 'refuse', ask: 'Can I limit how much people use?', answer: 'Yes. Set a daily limit per user, for the whole app, or both.'},
  {id: 'job', step: 'report', ask: 'What did one job cost in total?', answer: 'Tie each call to the job it was for. Retries and second models then add up to one number.'},
  {id: 'check', step: 'compare', ask: 'Do my numbers match the provider’s?', answer: 'A daily check compares your recorded tokens with the OpenAI and Anthropic usage reports.'},
  {id: 'cache', step: 'report', ask: 'Is prompt caching saving me money?', answer: 'The report shows how often the cache was used and what it saved, per model.'},
  {id: 'slow', step: 'report', ask: 'Which model is slow?', answer: 'The report shows the average time per model, and the time 95% of calls stay under.'},
  {id: 'client', step: 'call', ask: 'Does it work with my AI client?', answer: 'It reads OpenAI, Anthropic and Gemini replies, and laravel/ai. For anything else, you write one small reader.'},
  {id: 'charge', step: 'record', ask: 'Can I charge my users for it?', answer: 'Not with the tracker alone. It counts calls and charges nobody. AI billing adds that part.', more: ['See the same call paid from a wallet ↓', 'on']},
];
const NODES = {
  hold: [270, -166, 440, 'billing', ['Holds credit', 'sets the estimated price aside'], ['LedgerGate::authorize()', 'posts ai_hold']],
  charge: [270, -92, 316, 'billing', ['Charges the real price', 'or gives it all back if the call failed'], ['LedgerGate::settle()', 'posts ai_charge, or ai_release on void']],
  wallet: [785, -166, 175, 'ledger', ['The user’s wallet', 'prepaid credit'], ['wallet', 'owned by a user']],
  earned: [785, -92, 175, 'ledger', ['Your income', 'what users paid'], ['ai.revenue', 'system account']],
  request: [20, 60, 175, 'app', ['A user asks', 'chat, search, images'], ['UsageRequest', 'who, what for, which model']],
  provider: [20, 165, 175, 'app', ['AI provider', 'the model you call'], ['Your own client', 'HTTP, SDK or laravel/ai']],
  report: [20, 375, 175, 'app', ['Provider’s report', 'what it says you used'], ['Usage API', 'admin key']],
  ask: [270, 60, 210, 'tracker', ['Before the call', 'asks if it may go ahead'], ['authorize()', 'on the Tracker']],
  gate: [500, 60, 210, 'tracker', ['Gatekeeper', 'checks the daily limits'], ['UsageGate', 'CapOnlyGate by default']],
  settle: [270, 165, 210, 'tracker', ['After the call', 'counts the tokens'], ['settle()', 'or void() if it failed']],
  prices: [500, 165, 210, 'tracker', ['Your price list', 'what a token costs'], ['prices', 'nanos per token, in config']],
  calls: [270, 270, 440, 'tracker', ['Call history', 'who asked, what for, tokens and cost'], ['model_calls', 'one row per call, good or bad']],
  compare: [270, 375, 440, 'tracker', ['Daily comparison', 'your numbers against theirs'], ['ai-cost-tracker:reconcile', 'tokens per model and UTC day']],
  refused: [785, 60, 175, 'out', ['Limit reached', 'the call is never sent'], ['UsageRefused', 'limit and used']],
  totals: [785, 270, 175, 'out', ['Your reports', 'per model and per day'], ['UsageReport', 'byModel(), byDay()']],
  alert: [785, 375, 175, 'out', ['A warning', 'when the numbers differ'], ['Failed command', 'past your tolerance']],
};
const EDGES = {
  gate_hold: ['M650,60V-114', 'credit?', 658, 2],
  gate_charge: ['M540,60V-40', 'result', 548, 2],
  hold_wallet: ['M710,-140H785', 'set aside', 747, -148, 'middle'],
  charge_earned: ['M586,-66H785', 'the price', 747, -74, 'middle'],
  charge_wallet: ['M560,-92V-103H747V-126H785', 'the rest', 600, -99],
  request_ask: ['M195,86H270', 'asks', 232, 78, 'middle'],
  ask_gate: ['M480,86H500', '', 0, 0],
  gate_refused: ['M710,86H785', 'too many', 747, 78, 'middle'],
  request_provider: ['M107,112V165', 'the call', 115, 143],
  provider_settle: ['M195,191H270', 'tokens', 232, 183, 'middle'],
  prices_settle: ['M500,191H480', '', 0, 0],
  settle_gate: ['M460,165C460,132 540,146 540,112', 'done', 552, 143],
  settle_calls: ['M375,217V270', 'saved', 383, 248],
  calls_totals: ['M710,296H785', 'totals', 747, 288, 'middle'],
  report_compare: ['M195,401H270', 'usage', 232, 393, 'middle'],
  calls_compare: ['M490,322V375', 'compare', 498, 353],
  compare_alert: ['M710,401H785', 'a gap', 747, 393, 'middle'],
};
const STEPS = {
  hold: {name: 'Hold credit', view: 'on', on: ['request', 'ask', 'gate', 'hold', 'wallet'], via: ['request_ask', 'ask_gate', 'gate_hold', 'hold_wallet'], plain: 'Now the gatekeeper checks the user’s credit too. The estimated price is set aside before the call. An empty wallet stops it.', code: 'Set the gate to LedgerGate. It posts ai_hold from wallet to ai.held, then runs CapOnlyGate for your daily caps.', run: `// config/ai-cost-tracker.php
'gate' => Ikidnapmyself\\AiBilling\\LedgerGate::class,`},
  charge: {name: 'Charge the call', view: 'on', on: ['provider', 'settle', 'prices', 'gate', 'charge', 'wallet', 'earned'], via: ['provider_settle', 'prices_settle', 'settle_gate', 'gate_charge', 'charge_earned', 'charge_wallet'], plain: 'The tokens are counted, so the real price is known. The user pays that, and the rest of the hold goes back.', code: 'Your settle() call doesn’t change. The tracker records the call, then hands it to LedgerGate, which posts one ai_charge keyed on the call’s id.', run: '$tracker->settle($authorization, new TokenUsage(inputTokens: 80_000, outputTokens: 10_000));'},
  release: {name: 'If the call fails', view: 'on', on: ['provider', 'settle', 'gate', 'charge', 'wallet'], via: ['provider_settle', 'settle_gate', 'gate_charge', 'charge_wallet'], plain: 'No answer, no charge. The whole hold goes back to the user’s wallet.', code: 'void() posts ai_release from ai.held back to wallet. track() voids the call when your closure throws.', run: '$reply = $tracker->track($request, fn () => $client->send($prompt));'},
  ask: {name: 'Ask first', on: ['request', 'ask', 'gate'], via: ['request_ask', 'ask_gate'], plain: 'Before anything is sent, the call has to be allowed.', code: 'authorize() runs the gate you configured. CapOnlyGate counts today’s settled calls per actor and in total.', run: `$authorization = $tracker->authorize(new UsageRequest(
    'anthropic', 'claude-sonnet-4-5', subject: $document, actor: $user,
));`},
  refuse: {name: 'Stop at the limit', on: ['request', 'ask', 'gate', 'refused'], via: ['request_ask', 'ask_gate', 'gate_refused'], plain: 'The user has reached today’s limit, so it stops here. Nothing is sent and nothing is billed.', code: 'authorize() throws UsageRefused, with the limit and how many calls were used.', run: `'caps' => ['daily_per_actor' => 100, 'daily_total' => 5_000],`},
  call: {name: 'Make the call', on: ['request', 'provider'], via: ['request_provider'], plain: 'Your app talks to the AI provider the way it does today.', code: 'track() wraps your call, reads the usage from the reply and settles it. Your inference key stays in your own client.', run: '$reply = $tracker->track($request, fn () => $client->send($prompt));'},
  record: {name: 'Record', on: ['provider', 'settle', 'prices', 'calls'], via: ['provider_settle', 'prices_settle', 'settle_calls'], plain: 'The reply says how many tokens it used. The call is saved with its cost, whether you could use the answer or not.', code: 'One model_calls row per call: input, output, cache read and cache write tokens, priced in nanos from your config.', run: `$call = $tracker->settle($authorization, new TokenUsage(inputTokens: 1_200, outputTokens: 300));

$call->cost_nanos; // 8100000, which is $0.0081`},
  report: {name: 'See the totals', on: ['calls', 'totals'], via: ['calls_totals'], plain: 'See what you spent per model and per day, what the cache saved and what was wasted on failed calls.', code: 'UsageReport sums the rows between two days. Every total keeps the provider’s currency. For one job, sum its calls by subject.', run: `app(UsageReport::class)->byModel($from, $to);
ModelCall::query()->forSubject($document)->sum('cost_nanos');`},
  compare: {name: 'Compare', on: ['report', 'compare', 'calls', 'alert'], via: ['report_compare', 'calls_compare', 'compare_alert'], plain: 'Once a day, your numbers are held against the provider’s own report. A gap means a call you didn’t record.', code: 'Compares input and output tokens per model for a UTC day with the OpenAI and Anthropic usage APIs. It fails past the tolerance you set.', run: `Schedule::command('ai-cost-tracker:reconcile')->dailyAt('06:00');`},
};
const PKG = 'tracker';
const VIEWS = {
  off: ['Just the tracker', '0 0 980 455'],
  on: ['Charge users too', '0 -218 980 673', 'hold'],
};
const START = 'off';
const ZONES = [
  ['billing', 254, 472, 'laravel-ai-billing', -208, 180],
  ['ledger', 773, 199, 'laravel-double-entry-ledger', -208, 180],
  ['app', 8, 199, 'Your app', 10, 433],
  ['tracker', 254, 472, 'laravel-ai-cost-tracker', 10, 433],
  ['out', 773, 199, 'What comes out', 10, 433],
];
const ONLY = {billing: 'on', ledger: 'on', settle_gate: 'on'};
const OFFER = {view: 'on', title: 'Let users pay for their calls', text: 'AI billing plugs into the tracker you already have. Composer brings the ledger along, and your calls stay as they are.'};

// Everything below is the same in docs/how.js of all three packages.
const REPO = {ledger: 'laravel-double-entry-ledger', tracker: 'laravel-ai-cost-tracker', billing: 'laravel-ai-billing'};
const flow = () => Object.keys(STEPS).filter(id => (STEPS[id].view ?? state.view) === state.view);
const SETS = {risks: RISKS, needs: NEEDS};
const esc = text => String(text).replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));

document.head.append(Object.assign(document.createElement('style'), {textContent: `
.how[data-side=billing],.how [data-side=billing]{--c:light-dark(#a3203f,#ff8fa8);--on:light-dark(#fff,#1a070b)}.how[data-side=tracker],.how [data-side=tracker]{--c:light-dark(#1f47c4,#8aa6ff);--on:light-dark(#fff,#0b1020)}
.how[data-view=off] .v-on,.how[data-view=on] .v-off{display:none}.how .get.offer{margin:18px 0 0}.how [data-owner=gap] rect{stroke-dasharray:6 5}.how .get.offer p a{color:inherit;font-weight:600}
.how .steps2 [hidden]{display:none}
.how .stage{position:relative}.how .explore{display:none}
.how.idle .top,.how.idle .steps2,.how.idle .say,.how.idle .offer{display:none}
.how.idle .explore{display:flex;position:absolute;inset:1px;align-items:flex-end;justify-content:center;padding:0 16px 28px;border:0;border-radius:13px;background:linear-gradient(transparent 45%,color-mix(in srgb,var(--bg) 88%,transparent) 88%);cursor:pointer}
.how .explore span{padding:13px 30px;border-radius:999px;background:var(--c);color:var(--on);font-size:18px;font-weight:600;box-shadow:0 6px 24px rgba(0,0,0,.28)}
.how .explore:hover span{filter:brightness(1.12)}.how .explore:focus-visible{outline-offset:-6px}
.how .also{border:0;background:none;padding:0;min-height:0;text-align:left;font-size:16px;text-decoration:underline;text-underline-offset:3px;display:inline-block;margin-top:10px;color:inherit;font-weight:600}.how .also[hidden]{display:none}
.how{text-align:left}.how[data-side=ledger],.how [data-side=ledger]{--c:light-dark(#0b5d63,#62b6bc);--on:light-dark(#fff,#101014)}
.how [data-side=out]{--c:light-dark(#5a6068,#a9b0ba);--on:light-dark(#fff,#101014)}
.how .asks{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:22px}
.how .asks button{display:flex;flex-direction:column;justify-content:space-between;gap:14px;text-align:left;font-size:16px;line-height:1.35;font-weight:600;padding:14px;border-radius:12px;border:1px solid var(--rule);background:var(--bg);color:var(--ink)}
.how .asks button:hover{border-color:var(--c)}
.how .asks button[aria-pressed=true]{background:var(--c);border-color:var(--c);color:var(--on)}
.how .top{display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;margin-bottom:12px}
.how .set{display:inline-flex;flex-wrap:wrap;background:var(--panel);border:1px solid var(--rule);border-radius:12px;padding:3px}
.how .set button{border:0;background:transparent;border-radius:9px;min-height:44px;padding:6px 14px;font-size:15px;color:var(--ink)}
.how .set button[aria-pressed=true]{background:var(--ink);color:var(--bg)}
.how .map{position:relative;overflow-x:auto;border:1px solid var(--rule);border-radius:14px;background:var(--bg)}
.how svg{display:block;width:100%;min-width:820px;height:auto}
.how .zone rect{fill:color-mix(in srgb,var(--c) 5%,var(--bg));stroke:transparent;stroke-width:2.5}
.how .zone.on rect{fill:color-mix(in srgb,var(--c) 17%,var(--bg));stroke:var(--c)}
.how .zone:not(.on) text{opacity:.7}
.how .zone.on text{font-size:13px;font-weight:700}
.how .zone text{font:600 12px Inter,system-ui,sans-serif;fill:var(--c)}
.how .node rect{fill:var(--bg);stroke:color-mix(in srgb,var(--c) 38%,var(--bg));stroke-width:1.5}
.how .node .a{font:600 14px Inter,system-ui,sans-serif;fill:var(--ink)}
.how .node .b{font:11.5px Inter,system-ui,sans-serif;fill:var(--soft)}
.how.code .node .a{font:600 12.5px var(--mono)}
.how .node.on rect{fill:var(--c);stroke:var(--c)}
.how .node.on text{fill:var(--on)}
.how .edge path{fill:none;stroke:var(--soft);opacity:.45;stroke-width:1.5;marker-end:url(#how-a)}
.how .edge text{display:none;font:600 12px Inter,system-ui,sans-serif;fill:var(--ink);paint-order:stroke;stroke:var(--bg);stroke-width:5px;stroke-linejoin:round}
.how .edge.on path{stroke:var(--ink);opacity:1;stroke-width:2.5;stroke-dasharray:7 5}
.how .edge.on text{display:block}
.how .steps2{display:flex;gap:6px;overflow-x:auto;padding:14px 2px 12px}
.how .steps2 button{flex:none;border-radius:999px;font-size:15px;color:var(--ink)}
.how .steps2 button[aria-current=step]{background:var(--ink);border-color:var(--ink);color:var(--bg)}
.how .say{background:var(--bg);border:1px solid var(--rule);border-radius:14px;padding:20px}
.how .say h3,.how .get h3{font-family:"Libre Caslon Text",Georgia,serif;font-weight:400;font-size:25px;margin:0 0 8px}
.how .say p{font-size:17px;margin:0 0 14px}
.how .say pre{background:var(--panel);margin:0 0 14px}
.how .pickset{margin:0 auto 16px;display:flex;width:fit-content;max-width:100%}
.how dl{margin:0;font-size:15px;line-height:1.45}.how dl[hidden]{display:none}.how dt{font-weight:600}.how dd{margin:0 0 10px}.how dd:last-child{margin:0}.how dd a{color:inherit;text-underline-offset:3px}
.how .top{scroll-margin-top:72px}.how .walkers{display:flex;gap:8px}
.how .get{background:var(--c);color:var(--on);border-radius:14px;padding:22px;margin-bottom:26px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px 40px;align-items:start}
.how .get:has(dl[hidden]) code{align-self:center}
.how .get p{margin:0;font-size:18px}
.how .get code{display:block;background:color-mix(in srgb,var(--on) 14%,var(--c));color:inherit;border-radius:8px;padding:12px;font-size:14px}
:root .how .get code{overflow-wrap:anywhere}
.how .go2{display:flex;flex-wrap:wrap;gap:8px;}
.how .go2 a,.how .go2 button{display:inline-flex;align-items:center;min-height:44px;padding:8px 16px;border-radius:999px;border:1px solid currentColor;background:transparent;color:inherit;font-size:15px;font-weight:600;text-decoration:none}
.how .go2 .first{background:var(--on);color:var(--c);border-color:var(--on)}
.how .get :focus-visible{outline-color:var(--on)}
@media(prefers-reduced-motion:no-preference){.how .zone rect,.how .node rect{transition:fill .25s,stroke .25s}.how .edge.on path{animation:how-run 1s linear infinite}@keyframes how-run{to{stroke-dashoffset:-24}}}
@media(min-width:901px){.how .steps2{flex-wrap:wrap}}
@media(max-width:900px){.how .asks{grid-template-columns:repeat(2,minmax(0,1fr))}.how .get{grid-template-columns:minmax(0,1fr);gap:16px}}
@media(max-width:480px){.how .asks button{font-size:15px;padding:12px}.how .set{display:flex}.how .set button{flex:1 1 auto;padding:6px 10px}}
`}));

const only = view => view ? ` v-${view}` : '';
const side = owner => ` data-side="${REPO[owner] ? owner : 'out'}"`;
root.dataset.side = PKG;
root.className = 'how';
root.innerHTML = `
<div class="set pickset" role="group" aria-label="Questions"><button type="button" data-set="risks">What if it goes wrong?</button><button type="button" data-set="needs">What can it do for me?</button></div>
<div class="asks" role="group" aria-label="Pick a question"></div>
<div class="get"><div aria-live="polite"><h3></h3><p></p><button type="button" class="also" data-jump hidden></button></div><dl><dt>Where it stops</dt><dd class="limit"></dd><dt>The test for it</dt><dd><a class="proof"></a></dd></dl><code>composer require ikidnapmyself/${REPO[PKG]}</code><div class="go2"><a class="first" href="#try"></a><a href="#start">Add it to your app</a><button type="button" data-copy-install>Copy command</button><a href="https://github.com/ikidnapmyself/${REPO[PKG]}">GitHub</a></div></div>
<div class="top"><div class="set" role="group" aria-label="What to show">${Object.entries(VIEWS).map(([id, [label]]) => `<button type="button" data-show="${id}">${label}</button>`).join('')}</div><div class="set" role="group" aria-label="Level of detail"><button type="button" data-level="plain">In plain words</button><button type="button" data-level="code">In code</button></div></div>
<div class="stage"><div class="map" tabindex="0" role="group" aria-label="Diagram of the package. The text below describes the highlighted step.">
  <svg viewBox="0 0 980 455" aria-hidden="true">
    <defs><marker id="how-a" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" markerUnits="userSpaceOnUse" orient="auto"><path d="M0,0L10,5L0,10z" style="fill:var(--ink);stroke:none;opacity:1;animation:none"/></marker></defs>
    ${ZONES.map(([id, x, w, label, y, height]) => `<g class="zone${only(ONLY[id])}" data-owner="${id}"${side(id)}><rect x="${x}" y="${y}" width="${w}" height="${height}" rx="10"/><text x="${x + 12}" y="${y + 28}">${label}</text></g>`).join('')}
    ${Object.entries(EDGES).map(([id, [d, label, x, y, anchor = 'start']]) => `<g class="edge${only(ONLY[id] ?? id.split('_').map(n => ONLY[NODES[n][3]]).find(Boolean))}" data-edge="${id}"><path d="${d}"/><text x="${x}" y="${y}" text-anchor="${anchor}">${label}</text></g>`).join('')}
    ${Object.entries(NODES).map(([id, [x, y, w, owner]]) => `<g class="node${only(ONLY[owner])}" data-node="${id}" data-owner="${owner}"${side(owner)}><rect x="${x}" y="${y}" width="${w}" height="52" rx="8"/><text class="a" x="${x + 11}" y="${y + 22}"></text><text class="b" x="${x + 11}" y="${y + 40}"></text></g>`).join('')}
  </svg>
</div><button type="button" class="explore" data-explore><span>Explore it</span></button></div>
<div class="steps2" role="group" aria-label="Steps">${Object.keys(STEPS).map(id => `<button type="button" data-how-step="${id}">${STEPS[id].name}</button>`).join('')}</div>
<div class="say"><div aria-live="polite"><h3></h3><p></p></div><pre hidden></pre><div class="walkers"><button type="button" data-move="-1">Back</button><button type="button" class="main" data-move="1">Next step</button></div></div>
<div class="get offer v-${OFFER.view}" data-side="billing"><div><h3>${OFFER.title}</h3><p>${OFFER.text}</p></div><div><code>composer require ikidnapmyself/laravel-ai-billing</code><div class="go2" style="margin-top:14px"><a class="first" href="${PKG === 'billing' ? '' : 'https://ikidnapmyself.github.io/laravel-ai-billing/'}#try">Try AI billing</a><button type="button" data-copy-install>Copy command</button><a href="https://github.com/ikidnapmyself/laravel-ai-billing">GitHub</a></div></div></div>`;

const one = selector => root.querySelector(selector);
const all = selector => [...root.querySelectorAll(selector)];
const state = {set: 'risks', ask: RISKS[0], level: 'plain', step: RISKS[0].step, view: START, open: false};

function renderAsks() {
  one('.asks').innerHTML = SETS[state.set].map(q => `<button type="button" data-need="${q.id}">${esc(q.ask)}</button>`).join('');
  all('[data-set]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.set === state.set)));
}

function render(scroll) {
  const {ask, level} = state;
  const mine = Object.keys(NODES).filter(id => NODES[id][3] === PKG);
  const step = state.open ? STEPS[state.step] : {...STEPS[state.step], on: mine, via: Object.keys(EDGES).filter(id => id.split('_').every(n => mine.includes(n)))};
  root.classList.toggle('idle', !state.open);
  root.classList.toggle('code', level === 'code');
  root.dataset.view = state.view;
  one('.map svg').setAttribute('viewBox', VIEWS[state.view][1]);
  all('.set [data-show]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.show === state.view)));
  all('[data-how-step]').forEach(b => b.hidden = !flow().includes(b.dataset.howStep));
  all('[data-need]').forEach(b => b.setAttribute('aria-pressed', String(ask.id === b.dataset.need)));
  all('[data-level]').forEach(b => b.setAttribute('aria-pressed', String(level === b.dataset.level)));
  all('.zone').forEach(g => g.classList.toggle('on', step.on.some(id => NODES[id][3] === g.dataset.owner)));
  all('.node').forEach(g => {
    const [title, note] = NODES[g.dataset.node][level === 'code' ? 5 : 4];
    g.classList.toggle('on', step.on.includes(g.dataset.node));
    g.querySelector('.a').textContent = title;
    g.querySelector('.b').textContent = note;
  });
  all('.edge').forEach(g => g.classList.toggle('on', step.via.includes(g.dataset.edge)));
  all('[data-how-step]').forEach(b => b.dataset.howStep === state.step ? b.setAttribute('aria-current', 'step') : b.removeAttribute('aria-current'));
  one('.say h3').textContent = step.name;
  one('.say p').textContent = level === 'code' ? step.code : step.plain;
  one('.say pre').hidden = level !== 'code';
  one('.say pre').textContent = step.run;
  const at = flow().indexOf(state.step);
  one('[data-move="-1"]').disabled = at === 0;
  one('[data-move="1"]').disabled = at === flow().length - 1;
  one('.get h3').textContent = ask.ask;
  one('.get p').textContent = ask.answer;
  one('.also').hidden = !ask.more;
  [one('.also').textContent, one('.also').dataset.show] = ask.more ?? ['', ''];
  one('.get dl').hidden = !ask.test;
  one('.get .first').textContent = ask.test ? 'Try to break it' : 'Try it in your browser';
  if (ask.test) {
    one('.limit').textContent = ask.limit;
    one('.proof').textContent = ask.test[1];
    one('.proof').href = `https://github.com/ikidnapmyself/${REPO[PKG]}/blob/main/tests/${ask.test[0]}`;
  }
  if (scroll) {
    const map = one('.map');
    const boxes = step.on.map(id => NODES[id]);
    const left = Math.min(...boxes.map(n => n[0])), right = Math.max(...boxes.map(n => n[0] + n[2]));
    map.scrollTo({left: (left + right) / 2 * one('svg').clientWidth / 980 - map.clientWidth / 2, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
    const chips = one('.steps2');
    chips.scrollLeft = one('[aria-current=step]').offsetLeft - chips.offsetLeft - 16;
  }
}

root.addEventListener('click', async event => {
  const button = event.target.closest('button');
  if (!button) return;
  const {need, level, howStep: step, move, set} = button.dataset;
  if ('copyInstall' in button.dataset) {
    try { await navigator.clipboard.writeText(button.closest('.get').querySelector('code').textContent); button.textContent = 'Copied'; } catch { button.textContent = 'Select and copy'; }
    setTimeout(() => button.textContent = 'Copy command', 1600);
    return;
  }
  state.open = true;
  if (set) { state.set = set; renderAsks(); }
  if (set || need) {
    state.ask = need ? SETS[state.set].find(q => q.id === need) : SETS[state.set][0];
    state.step = state.ask.step;
    state.view = STEPS[state.step].view ?? state.view;
  }
  if (button.dataset.show) {
    state.view = button.dataset.show;
    state.step = VIEWS[state.view][2] ?? state.ask.step;
  }
  if (level) state.level = level;
  if (step) state.step = step;
  if (move) state.step = flow()[flow().indexOf(state.step) + Number(move)];
  render(true);
  if ('explore' in button.dataset) one('[aria-current=step]').focus({preventScroll: true});
  if ('jump' in button.dataset) one('.top').scrollIntoView({behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
});
renderAsks();
render(true);
}
