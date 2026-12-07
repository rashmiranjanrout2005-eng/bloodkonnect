const GROUPS = ["A+", "A-", "B+", "B-", "AB+", "AB-", "O+", "O-"];
const LOCATIONS = ["Central Hospital", "City Blood Bank", "North Zone", "South Zone", "East Zone", "West Zone", "Airport Road", "Railway Colony", "University Area", "Market Square"];
const LOC_COORDS = [{x:390,y:138},{x:265,y:195},{x:390,y:42},{x:150,y:220},{x:555,y:42},{x:80,y:138},{x:660,y:118},{x:225,y:115},{x:480,y:220},{x:535,y:148}];
const EDGES = [[0,1,3],[0,2,5],[0,9,2],[1,3,4],[1,8,6],[2,4,7],[2,6,4],[3,5,5],[3,7,3],[4,6,3],[5,7,4],[5,8,8],[6,9,6],[7,9,5],[8,9,3]];

class BloodBankEngine {
  constructor() {
    this.stock = new Array(8).fill(0);
    this.batches = []; this.donors = []; this.hashTable = {};
    this.emergencyHeap = []; this.normalQueue = []; this.undoStack = [];
    this.day = 0; this.served = 0; this.nextDonorId = 1001; this.nextBatchId = 1; this.nextReqId = 1; this.seq = 1;
    this.adj = Array.from({length:10}, () => Array(10).fill(0));
    EDGES.forEach(([a,b,km]) => { this.adj[a][b] = this.adj[b][a] = km; });
  }
  canDonate(dIdx, rIdx) {
    const d = GROUPS[dIdx], r = GROUPS[rIdx];
    if (d.endsWith('+') && !r.endsWith('+')) return false;
    if (d.includes('A') && !r.includes('A')) return false;
    if (d.includes('B') && !r.includes('B')) return false;
    return true;
  }
  insertBatchSorted(group, units, days) {
    const batch = { id: this.nextBatchId++, group, units, days };
    const idx = this.batches.findIndex(b => b.days > days);
    if (idx === -1) this.batches.push(batch); else this.batches.splice(idx, 0, batch);
    this.stock[group] += units; return batch;
  }
  registerDonor(name, age, group, loc, phone) {
    const donor = { id: this.nextDonorId++, name, age, group, loc, phone, available: true, approved: true };
    this.donors.push(donor); this.hashTable[donor.id] = donor;
    const b = this.insertBatchSorted(group, 1, 35);
    this.undoStack.push({ type: 'DONATE', group, units: 1, batchId: b.id, day: this.day });
    return donor;
  }
  issueUnits(group, units) {
    let rem = units; const used = [];
    for (let i = 0; i < this.batches.length && rem > 0;) {
      const b = this.batches[i];
      if (b.group !== group) { i++; continue; }
      const take = Math.min(b.units, rem);
      used.push({...b, units: take}); b.units -= take; this.stock[group] -= take; rem -= take;
      if (b.units === 0) this.batches.splice(i, 1); else i++;
    }
    return used;
  }
  raiseRequest(patient, group, units, loc, severity) {
    const req = { id: this.nextReqId++, patient, group, units, loc, severity, seq: this.seq++ };
    if (severity > 0) { this.emergencyHeap.push(req); this.siftUp(this.emergencyHeap.length - 1); }
    else this.normalQueue.push(req);
    return req;
  }
  before(a, b) { return a.severity < b.severity || (a.severity === b.severity && a.seq < b.seq); }
  siftUp(i) {
    while (i > 0) {
      const p = Math.floor((i - 1) / 2);
      if (!this.before(this.emergencyHeap[i], this.emergencyHeap[p])) break;
      [this.emergencyHeap[i], this.emergencyHeap[p]] = [this.emergencyHeap[p], this.emergencyHeap[i]]; i = p;
    }
  }
  siftDown(i) {
    const n = this.emergencyHeap.length;
    while (true) {
      let l = 2*i+1, r = l+1, m = i;
      if (l < n && this.before(this.emergencyHeap[l], this.emergencyHeap[m])) m = l;
      if (r < n && this.before(this.emergencyHeap[r], this.emergencyHeap[m])) m = r;
      if (m === i) break;
      [this.emergencyHeap[i], this.emergencyHeap[m]] = [this.emergencyHeap[m], this.emergencyHeap[i]]; i = m;
    }
  }
  popHeap() {
    if (!this.emergencyHeap.length) return null;
    const top = this.emergencyHeap[0], last = this.emergencyHeap.pop();
    if (this.emergencyHeap.length) { this.emergencyHeap[0] = last; this.siftDown(0); }
    return top;
  }
  processNext() {
    const isEmerg = this.emergencyHeap.length > 0;
    const req = isEmerg ? this.emergencyHeap[0] : this.normalQueue[0];
    if (!req) return { ok: false, msg: "No pending requests." };
    let useGroup = req.group, ok = this.stock[useGroup] >= req.units;
    if (!ok && isEmerg)
      for (let g = 0; g < 8; g++) if (g !== req.group && this.canDonate(g, req.group) && this.stock[g] >= req.units) { useGroup = g; ok = true; break; }
    if (!ok) {
      const nearest = isEmerg ? this.findNearestDonors(req.loc, req.group, 3) : [];
      return { ok: false, shortage: true, req, nearest, msg: `Shortage for #${req.id}. Dijkstra fallback active.` };
    }
    const used = this.issueUnits(useGroup, req.units);
    this.undoStack.push({ type: 'ISSUE', group: useGroup, units: req.units, used, day: this.day });
    if (isEmerg) this.popHeap(); else this.normalQueue.shift();
    this.served++;
    return { ok: true, req, useGroup, msg: `Issued ${req.units}u ${GROUPS[useGroup]} to ${req.patient}.` };
  }
  undoLast() {
    if (!this.undoStack.length) return "Undo stack empty.";
    const tx = this.undoStack.pop();
    if (tx.type === 'DONATE') {
      const idx = this.batches.findIndex(b => b.id === tx.batchId);
      if (idx === -1 || this.batches[idx].units < tx.units) { this.undoStack.push(tx); return "Cannot undo."; }
      this.batches[idx].units -= tx.units; this.stock[tx.group] -= tx.units;
      if (this.batches[idx].units === 0) this.batches.splice(idx, 1);
      return `pop() -> Undone donation of ${tx.units}u ${GROUPS[tx.group]}.`;
    } else {
      tx.used.forEach(piece => {
        const rem = piece.days - (this.day - tx.day);
        if (rem > 0) {
          const ex = this.batches.find(b => b.id === piece.id);
          if (ex) ex.units += piece.units;
          else { const r = {...piece, days: rem}; const idx = this.batches.findIndex(b => b.days > rem); if (idx === -1) this.batches.push(r); else this.batches.splice(idx, 0, r); }
          this.stock[tx.group] += piece.units;
        }
      });
      this.served = Math.max(0, this.served - 1);
      return `pop() -> Restored ${tx.units}u ${GROUPS[tx.group]}.`;
    }
  }
  advanceDays(days = 5) {
    this.day += days; let wasted = 0;
    this.batches = this.batches.filter(b => { b.days -= days; if (b.days <= 0) { this.stock[b.group] -= b.units; wasted += b.units; return false; } return true; });
    return wasted;
  }
  dijkstra(src) {
    const dist = Array(10).fill(Infinity), par = Array(10).fill(-1), vis = Array(10).fill(false);
    dist[src] = 0;
    for (let s = 0; s < 10; s++) {
      let u = -1;
      for (let i = 0; i < 10; i++) if (!vis[i] && (u === -1 || dist[i] < dist[u])) u = i;
      if (u === -1 || dist[u] === Infinity) break;
      vis[u] = true;
      for (let v = 0; v < 10; v++) if (this.adj[u][v] > 0 && dist[u] + this.adj[u][v] < dist[v]) { dist[v] = dist[u] + this.adj[u][v]; par[v] = u; }
    }
    return { dist, par };
  }
  findNearestDonors(src, group, k = 3) {
    const { dist, par } = this.dijkstra(src);
    return this.donors.filter(d => d.approved && d.available && this.canDonate(d.group, group) && dist[d.loc] < Infinity)
      .map(d => { const path = []; for (let c = d.loc; c !== -1; c = par[c]) path.unshift(c); return { donor: d, km: dist[d.loc], path }; })
      .sort((a, b) => a.km - b.km).slice(0, k);
  }
}
