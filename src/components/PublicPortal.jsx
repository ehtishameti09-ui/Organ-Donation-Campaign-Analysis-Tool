import { useEffect, useRef, useState } from 'react';
import { Chart, registerables } from 'chart.js';
import { getPublicOverviewViaAPI, publicReportUrl } from '../utils/api';

Chart.register(...registerables);

/**
 * Module 12 — Public Campaign Analysis & Awareness Portal.
 *
 * Open to everyone, no sign-in. Every number comes from /api/public/overview,
 * which only returns network-wide totals that have already been through the
 * server's small-number suppression (null = "fewer than min_cell", hidden; the
 * threshold comes from the server, config/public_portal.php). Nothing on
 * this page can identify a patient, donor or hospital.
 *
 * The FAQs and myth-busting below are fixed page content, not database data:
 * they change with an edit and a deploy, the way any page copy does.
 */

// Validated categorical slots (light surface). Slot 2 sits below 3:1 contrast,
// so every chart also has a table view.
const SERIES_1 = '#257de0';
const SERIES_2 = '#f47230';
const INK = '#48566b';      // --text2: axis labels and ticks
const GRID = '#eef1f5';     // recessive grid

const fmtCount = (v, k) => (v === null || v === undefined ? `Fewer than ${k}` : Number(v).toLocaleString());
const pct = (r) => (r?.rate === null || r?.rate === undefined ? 'Not published' : `${r.rate}%`);
const fmtDate = (iso) => (iso ? new Date(`${iso}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' }) : '');

const FAQS = [
  {
    q: 'Who can register as an organ donor?',
    a: 'Any adult can register their wish to donate. There is no fixed upper age limit: what matters is the health of the organs at the time of donation, which doctors assess then, not now. Having a medical condition does not by itself stop you registering.',
  },
  {
    q: 'Which organs and tissues can be donated?',
    a: 'Kidneys, liver, heart, lungs, pancreas and intestines, as well as tissues such as corneas. One deceased donor can help up to eight people through their organs, and many more through tissue. Living donors most often give a kidney or part of their liver to a relative.',
  },
  {
    q: 'Is organ donation legal in Pakistan, and can organs be bought or sold?',
    a: 'Donation is legal and regulated under the Transplantation of Human Organs and Tissues Act 2010. Buying or selling organs is a criminal offence. Every donation and transplant recorded here goes through hospital verification and multi-step approval.',
  },
  {
    q: 'How are organs allocated to patients?',
    a: 'By a published, explainable scoring policy: medical urgency, time on the waiting list, expected benefit, age and distance. Every allocation is ranked, and any decision that does not go to the top-ranked patient has to be justified in writing and is monitored by automatic governance checks. The fairness summary below reports how often that happens.',
  },
  {
    q: 'Does my family need to know?',
    a: 'Yes, please tell them. Families are asked about donation at a very difficult moment, and knowing your wish makes it far easier for them to honour it.',
  },
  {
    q: 'Can I change my mind?',
    a: 'Yes, at any time, from your account settings. Registering is a statement of your wish, not a contract.',
  },
];

const MYTHS = [
  {
    myth: 'If I am a registered donor, doctors will not try as hard to save me.',
    fact: 'The team treating you is entirely separate from the transplant team, and donation is only considered after death has been confirmed by doctors who have nothing to do with transplantation.',
  },
  {
    myth: 'My religion does not allow organ donation.',
    fact: 'Most major faiths support donation as an act of charity that saves life, and many Islamic scholars and jurisprudence councils have ruled it permissible. If you are unsure, talk to a scholar you trust and to your family.',
  },
  {
    myth: 'I am too old or not healthy enough to donate.',
    fact: 'There is no fixed age limit, and doctors decide at the time of donation which organs can be used. People in their seventies have been donors.',
  },
  {
    myth: 'Donation disfigures the body, so there cannot be an open-casket funeral.',
    fact: 'Organs are recovered surgically with the same care as any operation, and the body is treated with respect. An open-casket funeral and prompt burial are usually still possible.',
  },
  {
    myth: 'Rich or famous people get organs first.',
    fact: 'Allocation follows a published scoring policy based on medical need. Wealth and status are not inputs, and every departure from the ranking is recorded with a reason and monitored.',
  },
];

/** One chart with a table view. `hidden` lists categories suppressed for privacy. */
const ChartCard = ({ title, subtitle, config, table, hidden = [], minCell }) => {
  const canvas = useRef(null);
  const chart = useRef(null);
  const [showTable, setShowTable] = useState(false);

  useEffect(() => {
    if (showTable || !canvas.current) return undefined;
    chart.current?.destroy();
    chart.current = new Chart(canvas.current, config);
    return () => { chart.current?.destroy(); chart.current = null; };
  }, [config, showTable]);

  return (
    <div className="card" style={{ padding: '18px', boxShadow: 'var(--shadow-sm)', minWidth: 0 }}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: '8px', alignItems: 'flex-start', flexWrap: 'wrap' }}>
        <div style={{ minWidth: 0 }}>
          <h3 style={{ fontSize: '15px', fontWeight: 700, color: 'var(--text1)' }}>{title}</h3>
          {subtitle && <p style={{ fontSize: '12px', color: 'var(--text3)', marginTop: '2px' }}>{subtitle}</p>}
        </div>
        <button type="button" className="btn btn-outline btn-sm" onClick={() => setShowTable(t => !t)} aria-pressed={showTable}>
          {showTable ? 'Show chart' : 'Show as table'}
        </button>
      </div>
      {showTable ? (
        <div style={{ overflowX: 'auto', marginTop: '12px' }}>
          <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: '13px' }}>
            <thead>
              <tr style={{ textAlign: 'left', color: 'var(--text3)', borderBottom: '1px solid var(--border)' }}>
                {table.head.map(h => <th key={h} style={{ padding: '6px 8px', fontWeight: 600 }}>{h}</th>)}
              </tr>
            </thead>
            <tbody>
              {table.rows.map((r, i) => (
                <tr key={i} style={{ borderBottom: '1px solid var(--border)' }}>
                  {r.map((c, j) => <td key={j} style={{ padding: '6px 8px', color: j === 0 ? 'var(--text2)' : 'var(--text1)', fontWeight: j === 0 ? 500 : 600 }}>{c}</td>)}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : (
        <div style={{ position: 'relative', height: '240px', marginTop: '12px' }}>
          <canvas ref={canvas} role="img" aria-label={`${title} chart. Use "Show as table" for the figures.`} />
        </div>
      )}
      {hidden.length > 0 && (
        <p style={{ fontSize: '11px', color: 'var(--text3)', marginTop: '8px' }}>
          Not shown to protect privacy (fewer than {minCell} people, or hidden so that one can't be worked out): {hidden.join(', ')}.
        </p>
      )}
    </div>
  );
};

const baseOptions = ({ percent = false, horizontal = false, legend = false, minCell } = {}) => ({
  responsive: true,
  maintainAspectRatio: false,
  indexAxis: horizontal ? 'y' : 'x',
  interaction: { mode: 'index', intersect: false },
  plugins: {
    legend: { display: legend, position: 'top', align: 'start', labels: { color: INK, boxWidth: 12, boxHeight: 12, font: { size: 12 } } },
    tooltip: {
      callbacks: {
        label: (c) => {
          const v = horizontal ? c.parsed.x : c.parsed.y;
          const shown = v === null || Number.isNaN(v) ? `fewer than ${minCell} (hidden)` : (percent ? `${v}%` : Number(v).toLocaleString());
          return c.dataset.label ? `${shown}  ${c.dataset.label}` : shown;
        },
      },
    },
  },
  scales: {
    [horizontal ? 'y' : 'x']: { grid: { display: false }, ticks: { color: INK, font: { size: 11 } } },
    [horizontal ? 'x' : 'y']: {
      beginAtZero: true,
      ...(percent ? { max: 100, ticks: { color: INK, font: { size: 11 }, callback: (v) => `${v}%` } } : { ticks: { color: INK, font: { size: 11 }, precision: 0 } }),
      grid: { color: GRID },
      border: { display: false },
    },
  },
});

const bar = (label, data, color) => ({
  label, data, backgroundColor: color, hoverBackgroundColor: color, borderRadius: 4, borderSkipped: 'start', maxBarThickness: 34,
  borderColor: '#ffffff', borderWidth: 1,
});

const StatTile = ({ label, value, sub }) => (
  <div className="card" style={{ padding: '16px', boxShadow: 'var(--shadow-sm)' }}>
    <div style={{ fontSize: '11px', color: 'var(--text3)', textTransform: 'uppercase', letterSpacing: '.55px', fontWeight: 700 }}>{label}</div>
    <div style={{ fontSize: '28px', fontWeight: 750, color: 'var(--text1)', marginTop: '6px', lineHeight: 1.15 }}>{value}</div>
    {sub && <div style={{ fontSize: '12px', color: 'var(--text2)', marginTop: '4px' }}>{sub}</div>}
  </div>
);

const Section = ({ id, title, intro, children }) => (
  <section id={id} style={{ marginTop: '36px', scrollMarginTop: '80px' }}>
    <h2 style={{ fontSize: '20px', fontWeight: 750, color: 'var(--text1)' }}>{title}</h2>
    {intro && <p style={{ fontSize: '14px', color: 'var(--text2)', marginTop: '4px', maxWidth: '760px' }}>{intro}</p>}
    <div style={{ marginTop: '14px' }}>{children}</div>
  </section>
);

const grid = (min) => ({ display: 'grid', gridTemplateColumns: `repeat(auto-fit, minmax(min(100%, ${min}px), 1fr))`, gap: '14px' });

const hiddenLabels = (items, key = 'value') => items.filter(i => i[key] === null).map(i => i.label);

const PublicPortal = ({ embedded = false, onSignIn, onRegisterDonor }) => {
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [year, setYear] = useState('');
  const [configs, setConfigs] = useState(null);

  const load = () => {
    setError('');
    getPublicOverviewViaAPI()
      .then(d => { setData(d); setYear(String(d.report_years?.[0] ?? '')); })
      .catch(e => setError(e.message));
  };
  useEffect(load, []);

  // Chart configs are built once per payload so the charts are not rebuilt on every render.
  useEffect(() => {
    if (!data) return;
    const tq = data.transplants.by_quarter;
    const wq = data.waiting.by_quarter;
    const curve = data.survival.curve;
    const organs = data.transplants.by_organ.filter(o => o.value !== null);
    const so = data.survival.by_organ_1y.filter(o => o.patient.rate !== null);
    const minCell = data.min_cell;
    setConfigs({
      perQuarter: { type: 'bar', data: { labels: tq.map(q => q.label), datasets: [bar('Transplants', tq.map(q => q.value), SERIES_1)] }, options: baseOptions({ minCell }) },
      byOrgan: { type: 'bar', data: { labels: organs.map(o => o.label), datasets: [bar('Transplants', organs.map(o => o.value), SERIES_1)] }, options: baseOptions({ minCell, horizontal: true }) },
      waiting: {
        type: 'line',
        data: { labels: wq.map(q => q.label), datasets: [{ label: 'People waiting', data: wq.map(q => q.waiting), borderColor: SERIES_1, backgroundColor: SERIES_1, borderWidth: 2, pointRadius: 4, pointHoverRadius: 6, pointBorderColor: '#ffffff', pointBorderWidth: 2, tension: 0, spanGaps: false }] },
        options: baseOptions({ minCell }),
      },
      flow: {
        type: 'bar',
        data: { labels: wq.map(q => q.label), datasets: [bar('Joined the waiting list', wq.map(q => q.new_listings), SERIES_1), bar('Transplants performed', wq.map(q => q.transplants), SERIES_2)] },
        options: baseOptions({ minCell, legend: true }),
      },
      survival: {
        type: 'bar',
        data: { labels: curve.map(c => c.label), datasets: [bar('Patient survival', curve.map(c => c.patient.rate), SERIES_1), bar('Transplant still working', curve.map(c => c.graft.rate), SERIES_2)] },
        options: baseOptions({ minCell, percent: true, legend: true }),
      },
      survivalByOrgan: { type: 'bar', data: { labels: so.map(o => o.label), datasets: [bar('1-year patient survival', so.map(o => o.patient.rate), SERIES_1)] }, options: baseOptions({ minCell, percent: true, horizontal: true }) },
    });
  }, [data]);

  const h = data?.headline;
  const f = data?.fairness;
  const k = data?.min_cell;
  const fmt = (v) => fmtCount(v, k);

  return (
    <div style={{ background: 'var(--surface2)', minHeight: embedded ? undefined : '100vh' }}>
      {!embedded && (
        <header style={{ position: 'sticky', top: 0, zIndex: 20, background: 'var(--surface)', borderBottom: '1px solid var(--border)' }}>
          <div style={{ maxWidth: '1180px', margin: '0 auto', padding: '10px 16px', display: 'flex', alignItems: 'center', gap: '12px', flexWrap: 'wrap' }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: '10px', minWidth: 0, flex: '1 1 220px' }}>
              <div style={{ width: '34px', height: '34px', borderRadius: '9px', background: 'var(--primary)', display: 'flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0 }}>
                <svg viewBox="0 0 24 24" width="18" height="18" stroke="#fff" fill="none" strokeWidth="2"><path d="M22 12h-4l-3 9L9 3l-3 9H2" /></svg>
              </div>
              <div style={{ fontWeight: 700, fontSize: '14px', color: 'var(--text1)', lineHeight: 1.2 }}>Organ Donation Campaign Analysis Tool</div>
            </div>
            <nav style={{ display: 'flex', gap: '6px', flexWrap: 'wrap', alignItems: 'center' }}>
              <button type="button" className="btn btn-outline btn-sm" onClick={onSignIn}>Sign in</button>
              <button type="button" className="btn btn-primary btn-sm" onClick={onRegisterDonor}>Register as a donor</button>
            </nav>
          </div>
        </header>
      )}

      <main style={{ maxWidth: '1180px', margin: '0 auto', padding: embedded ? '0' : '0 16px 48px' }}>
        {/* Hero */}
        <section style={{ marginTop: embedded ? 0 : '28px', borderRadius: 'var(--radius-lg)', padding: '28px 24px', background: 'linear-gradient(135deg, var(--primary-dark), var(--primary))', color: '#fff' }}>
          <h1 style={{ fontSize: 'clamp(24px, 4vw, 34px)', fontWeight: 800, lineHeight: 1.15, maxWidth: '720px' }}>
            One donor can save up to eight lives.
          </h1>
          <p style={{ fontSize: '15px', marginTop: '10px', maxWidth: '680px', opacity: 0.92 }}>
            {h && h.waiting !== null
              ? `${fmt(h.waiting)} people are waiting for a transplant in our network. These are the real figures: how many transplants happen, how long the list is, how patients do afterwards, and how fairly organs are allocated.`
              : 'These are the real figures from our network: how many transplants happen, how long the waiting list is, how patients do afterwards, and how fairly organs are allocated.'}
          </p>
          <div style={{ display: 'flex', gap: '10px', marginTop: '18px', flexWrap: 'wrap' }}>
            {!embedded && (
              <button type="button" className="btn" onClick={onRegisterDonor}
                style={{ background: '#fff', color: 'var(--primary-dark)', fontWeight: 700, padding: '10px 18px' }}>
                Register as a donor
              </button>
            )}
            <a href="#portal-learn" className="btn" onClick={(e) => { e.preventDefault(); document.getElementById('portal-learn')?.scrollIntoView({ behavior: 'smooth' }); }}
              style={{ background: 'rgba(255,255,255,.14)', color: '#fff', border: '1px solid rgba(255,255,255,.35)', padding: '10px 18px', textDecoration: 'none' }}>
              Learn the facts
            </a>
          </div>
        </section>

        {error && (
          <div className="card" style={{ padding: '20px', marginTop: '20px', color: 'var(--text2)' }}>
            {error} <button type="button" className="btn btn-outline btn-sm" onClick={load} style={{ marginLeft: '8px' }}>Try again</button>
          </div>
        )}
        {!data && !error && <div className="card" style={{ padding: '24px', marginTop: '20px', color: 'var(--text3)' }}>Loading the latest figures…</div>}

        {data && (
          <>
            <p style={{ fontSize: '12px', color: 'var(--text3)', marginTop: '16px' }}>
              Figures up to {fmtDate(data.as_of)}, the end of the last complete quarter. Network totals only: no hospital or person is named, and any group of fewer than {data.min_cell} people is hidden.
            </p>

            {/* Headline / awareness statistics */}
            <div style={{ ...grid(170), marginTop: '12px' }}>
              <StatTile label="Waiting for a transplant" value={fmt(h.waiting)} sub="People on the waiting list" />
              <StatTile label="Transplants performed" value={fmt(h.transplants_total)} sub="Since records began" />
              {h.transplants_last_full_year && (
                <StatTile label={`Transplants in ${h.transplants_last_full_year.year}`} value={fmt(h.transplants_last_full_year.value)} sub="Last complete year" />
              )}
              <StatTile label="Alive one year later" value={pct(h.one_year_survival)}
                sub={h.one_year_survival.n !== null ? `Of ${h.one_year_survival.n.toLocaleString()} patients with a known outcome` : 'Too few known outcomes to publish'} />
              <StatTile label="Registered donors" value={fmt(h.registered_donors)} sub="People who have pledged" />
              <StatTile label="Hospitals taking part" value={fmt(h.hospitals)} sub="Approved on the network" />
            </div>

            {configs && (
              <>
                <Section id="portal-transplants" title="Transplants" intro="How many transplants are performed each quarter, and which organs.">
                  <div style={grid(420)}>
                    <ChartCard minCell={k} title="Transplants per quarter" subtitle="All organs" config={configs.perQuarter}
                      hidden={hiddenLabels(data.transplants.by_quarter)}
                      table={{ head: ['Quarter', 'Transplants'], rows: data.transplants.by_quarter.map(q => [q.label, fmt(q.value)]) }} />
                    <ChartCard minCell={k} title="Transplants by organ" subtitle="Since records began" config={configs.byOrgan}
                      hidden={hiddenLabels(data.transplants.by_organ)}
                      table={{ head: ['Organ', 'Transplants'], rows: data.transplants.by_organ.map(o => [o.label, fmt(o.value)]) }} />
                  </div>
                </Section>

                <Section id="portal-waiting" title="The waiting list" intro="People join the list when their need for a transplant is verified, and leave it when they receive one. More donors is the only way the line comes down.">
                  <div style={grid(420)}>
                    <ChartCard minCell={k} title="People waiting" subtitle="At the end of each quarter" config={configs.waiting}
                      hidden={hiddenLabels(data.waiting.by_quarter, 'waiting')}
                      table={{ head: ['Quarter', 'People waiting'], rows: data.waiting.by_quarter.map(q => [q.label, fmt(q.waiting)]) }} />
                    <ChartCard minCell={k} title="Joining the list vs transplants" subtitle="Per quarter" config={configs.flow}
                      hidden={[...new Set([...hiddenLabels(data.waiting.by_quarter, 'new_listings'), ...hiddenLabels(data.waiting.by_quarter, 'transplants')])]}
                      table={{ head: ['Quarter', 'Joined the list', 'Transplants'], rows: data.waiting.by_quarter.map(q => [q.label, fmt(q.new_listings), fmt(q.transplants)]) }} />
                  </div>
                </Section>

                <Section id="portal-survival" title="How patients do afterwards" intro="Survival counts only patients whose outcome at that point is known; nobody is guessed at. The same definition is used by the hospitals' own outcome reports.">
                  <div style={grid(420)}>
                    <ChartCard minCell={k} title="Survival after a transplant" subtitle="Patient alive, and transplant still working" config={configs.survival}
                      table={{ head: ['After', 'Patient survival', 'Transplant still working'], rows: data.survival.curve.map(c => [c.label, pct(c.patient), pct(c.graft)]) }} />
                    <ChartCard minCell={k} title="One-year survival by organ" subtitle="Patients alive one year after their transplant" config={configs.survivalByOrgan}
                      hidden={data.survival.by_organ_1y.filter(o => o.patient.rate === null).map(o => o.label)}
                      table={{ head: ['Organ', '1-year survival', 'Known outcomes'], rows: data.survival.by_organ_1y.map(o => [o.label, pct(o.patient), fmt(o.patient.n)]) }} />
                  </div>
                </Section>
              </>
            )}

            {/* Fairness summary — the public face of Module 11 */}
            <Section id="portal-fairness" title="How fairly organs are allocated"
              intro={`Every organ is offered by a published, explainable ranking. These figures cover the last ${f.window_months} months, for the whole network.`}>
              <div style={grid(230)}>
                <StatTile label="Went to the top-ranked patient" value={pct(f.top_ranked)}
                  sub={f.decisions !== null ? `Of ${f.decisions} allocation decisions. Every other choice needed a written clinical reason.` : 'Too few decisions to publish'} />
                <StatTile label="Age of chosen patients" value={f.age ? `${f.age.chosen_mean} yrs` : 'Not published'}
                  sub={f.age ? `Waiting-list average ${f.age.waitlist_mean} yrs (${f.age.difference > 0 ? '+' : ''}${f.age.difference})` : 'Too few decisions to publish'} />
                <StatTile label="Women among chosen patients" value={f.gender ? `${f.gender.chosen_women_pct}%` : 'Not published'}
                  sub={f.gender ? `Women on the waiting lists: ${f.gender.waitlist_women_pct}%` : 'Too few decisions to publish'} />
                <StatTile label="Governance alerts raised" value={fmt(f.governance.alerts_raised)}
                  sub={f.governance.acknowledged.rate !== null
                    ? `${f.governance.acknowledged.rate}% acknowledged with a written note${f.governance.median_hours_to_acknowledge !== null ? `, typically within ${f.governance.median_hours_to_acknowledge} h` : ''}`
                    : 'Automatic checks on overrides, survival, age patterns and delays'} />
              </div>
              <p style={{ fontSize: '12px', color: 'var(--text3)', marginTop: '10px', maxWidth: '820px' }}>
                The comparisons with the waiting list use the patients each organ was actually offered to, recorded at the time of the decision. A gap is a reason to look, not proof of unfairness: urgency and medical match differ between patients. Each hospital sees its own figures and acts on its own alerts.
              </p>
            </Section>
          </>
        )}

        {/* Educational content — fixed page content */}
        <Section id="portal-learn" title="Questions people ask">
          <div style={{ display: 'grid', gap: '8px' }}>
            {FAQS.map(item => (
              <details key={item.q} className="card" style={{ padding: '14px 16px' }}>
                <summary style={{ fontWeight: 650, fontSize: '14px', color: 'var(--text1)', cursor: 'pointer' }}>{item.q}</summary>
                <p style={{ fontSize: '14px', color: 'var(--text2)', marginTop: '8px', lineHeight: 1.6 }}>{item.a}</p>
              </details>
            ))}
          </div>
        </Section>

        <Section id="portal-myths" title="Myths and facts">
          <div style={grid(300)}>
            {MYTHS.map(m => (
              <div key={m.myth} className="card" style={{ padding: '16px' }}>
                <div style={{ fontSize: '11px', fontWeight: 700, letterSpacing: '.5px', textTransform: 'uppercase', color: 'var(--text3)' }}>Myth</div>
                <p style={{ fontSize: '14px', color: 'var(--text1)', fontWeight: 600, marginTop: '4px' }}>{m.myth}</p>
                <div style={{ fontSize: '11px', fontWeight: 700, letterSpacing: '.5px', textTransform: 'uppercase', color: 'var(--accent)', marginTop: '12px' }}>Fact</div>
                <p style={{ fontSize: '14px', color: 'var(--text2)', marginTop: '4px', lineHeight: 1.6 }}>{m.fact}</p>
              </div>
            ))}
          </div>
        </Section>

        {/* Public reports */}
        {data && (
          <Section id="portal-reports" title="Download the reports" intro="Spreadsheet (CSV) files with the same privacy protection as this page.">
            <div style={grid(300)}>
              <div className="card" style={{ padding: '16px' }}>
                <h3 style={{ fontSize: '15px', fontWeight: 700 }}>Annual transplant statistics</h3>
                <p style={{ fontSize: '13px', color: 'var(--text2)', marginTop: '4px' }}>Transplants, new registrations, the waiting list at year end and one-year survival, by organ. Complete years only.</p>
                {data.report_years.length ? (
                  <div style={{ display: 'flex', gap: '8px', marginTop: '12px', flexWrap: 'wrap', alignItems: 'center' }}>
                    <label htmlFor="portal-year" style={{ fontSize: '13px', color: 'var(--text2)' }}>Year</label>
                    <select id="portal-year" className="form-input" style={{ width: 'auto' }} value={year} onChange={e => setYear(e.target.value)}>
                      {data.report_years.map(y => <option key={y} value={y}>{y}</option>)}
                    </select>
                    <a className="btn btn-primary btn-sm" href={publicReportUrl('annual-statistics', { year })} download>Download CSV</a>
                  </div>
                ) : <p style={{ fontSize: '13px', color: 'var(--text3)', marginTop: '10px' }}>The first annual report appears once a full year of data is complete.</p>}
              </div>
              <div className="card" style={{ padding: '16px' }}>
                <h3 style={{ fontSize: '15px', fontWeight: 700 }}>Allocation fairness summary</h3>
                <p style={{ fontSize: '13px', color: 'var(--text2)', marginTop: '4px' }}>The fairness figures above, with what each one means, plus the governance alerts raised and how they were handled.</p>
                <a className="btn btn-primary btn-sm" style={{ marginTop: '12px', display: 'inline-block' }} href={publicReportUrl('fairness-summary')} download>Download CSV</a>
              </div>
            </div>
          </Section>
        )}

        {/* Closing call to action */}
        {!embedded && (
          <section style={{ marginTop: '40px', padding: '24px', borderRadius: 'var(--radius-lg)', background: 'var(--surface)', border: '1px solid var(--border)', display: 'flex', gap: '16px', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap' }}>
            <div style={{ minWidth: 0, flex: '1 1 320px' }}>
              <h2 style={{ fontSize: '19px', fontWeight: 750 }}>Ready to give someone a second chance?</h2>
              <p style={{ fontSize: '14px', color: 'var(--text2)', marginTop: '4px' }}>It takes a few minutes. Then tell your family.</p>
            </div>
            <button type="button" className="btn btn-primary" onClick={onRegisterDonor} style={{ padding: '10px 20px' }}>Register as a donor</button>
          </section>
        )}
      </main>
      {!embedded && (
        <footer style={{ padding: '20px', textAlign: 'center', fontSize: '13px', color: 'var(--text2)' }}>
          <a href="/privacy.html">Privacy Policy</a> &nbsp;·&nbsp; <a href="/terms.html">Terms of Service</a>
        </footer>
      )}
    </div>
  );
};

export default PublicPortal;
