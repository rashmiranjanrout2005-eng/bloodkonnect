#include "bloodbank.h"

const char *LOC[NUM_LOC] = {
    "Central Hospital", "City Blood Bank", "North Zone", "South Zone",
    "East Zone", "West Zone", "Airport Road", "Railway Colony",
    "University Area", "Market Square"};

int adj[NUM_LOC][NUM_LOC];

static void addEdge(int a, int b, int km) { adj[a][b] = adj[b][a] = km; }

void initGraph(void) {
    memset(adj, 0, sizeof(adj));
    addEdge(0, 1, 3); addEdge(0, 2, 5); addEdge(0, 9, 2);
    addEdge(1, 3, 4); addEdge(1, 8, 6); addEdge(2, 4, 7);
    addEdge(2, 6, 4); addEdge(3, 5, 5); addEdge(3, 7, 3);
    addEdge(4, 6, 3); addEdge(5, 7, 4); addEdge(5, 8, 8);
    addEdge(6, 9, 6); addEdge(7, 9, 5); addEdge(8, 9, 3);
}

typedef struct { int d, v; } HE;
static HE mh[NUM_LOC * NUM_LOC];
static int mhN = 0;

static void mhPush(int d, int v) {
    int i = mhN++; mh[i] = (HE){d, v};
    while (i > 0 && mh[i].d < mh[(i - 1) / 2].d) {
        HE t = mh[i]; mh[i] = mh[(i - 1) / 2]; mh[(i - 1) / 2] = t;
        i = (i - 1) / 2;
    }
}

static HE mhPop(void) {
    HE top0 = mh[0]; int i = 0; mh[0] = mh[--mhN];
    for (;;) {
        int l = 2 * i + 1, r = l + 1, m = i;
        if (l < mhN && mh[l].d < mh[m].d) m = l;
        if (r < mhN && mh[r].d < mh[m].d) m = r;
        if (m == i) break;
        HE t = mh[i]; mh[i] = mh[m]; mh[m] = t; i = m;
    }
    return top0;
}

void dijkstra(int src, int dist[], int par[]) {
    for (int i = 0; i < NUM_LOC; i++) { dist[i] = INF; par[i] = -1; }
    dist[src] = 0; mhN = 0; mhPush(0, src);
    while (mhN) {
        HE u = mhPop();
        if (u.d > dist[u.v]) continue;
        for (int i = 0; i < NUM_LOC; i++) {
            if (adj[u.v][i] && dist[u.v] + adj[u.v][i] < dist[i]) {
                dist[i] = dist[u.v] + adj[u.v][i];
                par[i] = u.v;
                mhPush(dist[i], i);
            }
        }
    }
}

static void printRoute(int par[], int v) {
    if (par[v] != -1) { printRoute(par, par[v]); printf(" -> "); }
    printf("%s", LOC[v]);
}

int eligible(Donor *d, int group) {
    return d->approved && d->available && canDonate(d->group, group);
}

int findNearest(int src, int group, int k) {
    int dist[NUM_LOC], par[NUM_LOC], found = 0;
    Donor *chosen[16] = {0};
    if (k > 16) k = 16;
    dijkstra(src, dist, par);
    printf("Nearest eligible donors for %s from %s:\n", GROUPS[group], LOC[src]);
    for (int i = 0; i < k; i++) {
        Donor *best = NULL;
        for (Donor *p = donorHead; p; p = p->next) {
            if (!eligible(p, group) || dist[p->loc] >= INF) continue;
            int taken = 0;
            for (int j = 0; j < found; j++) if (chosen[j] == p) taken = 1;
            if (!taken && (!best || dist[p->loc] < dist[best->loc])) best = p;
        }
        if (!best) break;
        chosen[found++] = best;
        printf("  %d. %s (%s) | %s | %d km | %s\n     route: ", found, best->name,
               GROUPS[best->group], LOC[best->loc], dist[best->loc], best->phone);
        printRoute(par, best->loc);
        printf("\n");
    }
    if (!found) printf("  No eligible donor reachable.\n");
    return found;
}

void finderMenu(void) {
    int g = readGroup(); if (g < 0) return;
    int l = readLoc(); if (l < 0) return;
    findNearest(l, g, 3);
}

void bfsDiscover(void) {
    int g = readGroup(); if (g < 0) return;
    int src = readLoc(); if (src < 0) return;
    int head = 0, tail = 0, hop[NUM_LOC], q[NUM_LOC], vis[NUM_LOC] = {0}, total = 0;
    q[tail++] = src; vis[src] = 1; hop[src] = 0;
    while (head < tail) {
        int u = q[head++], cnt = 0;
        printf("  hop %d  %-16s", hop[u], LOC[u]);
        for (Donor *p = donorHead; p; p = p->next)
            if (p->loc == u && eligible(p, g)) { printf("%s%s (%s)", cnt ? ", " : " : ", p->name, GROUPS[p->group]); cnt++; }
        if (!cnt) printf(" -");
        printf("\n");
        total += cnt;
        for (int i = 0; i < NUM_LOC; i++)
            if (adj[u][i] && !vis[i]) { vis[i] = 1; hop[i] = hop[u] + 1; q[tail++] = i; }
    }
    printf("Eligible donors found: %d\n", total);
}

static void dfs(int u, int vis[], int *count) {
    vis[u] = 1;
    printf("%s%s", (*count)++ ? " -> " : "", LOC[u]);
    for (int i = 0; i < NUM_LOC; i++) if (adj[u][i] && !vis[i]) dfs(i, vis, count);
}

void dfsTraverse(void) {
    int vis[NUM_LOC] = {0}, count = 0, src = readLoc();
    if (src < 0) return;
    dfs(src, vis, &count);
    printf("\n");
}

void displayGraph(void) {
    for (int i = 0; i < NUM_LOC; i++) {
        int c = 0;
        printf("%d %-16s ->", i, LOC[i]);
        for (int j = 0; j < NUM_LOC; j++) if (adj[i][j]) printf("%s %s (%d)", c++ ? "," : "", LOC[j], adj[i][j]);
        printf("\n");
    }
}
