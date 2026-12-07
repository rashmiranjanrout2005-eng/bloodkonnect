#include "bloodbank.h"

const char *GROUPS[NUM_GROUPS] = {"A+", "A-", "B+", "B-", "AB+", "AB-", "O+", "O-"};
int stock[NUM_GROUPS] = {0};
int currentDay = 0, totalDonated = 0, totalIssued = 0, totalWasted = 0, totalServed = 0;
Batch *batchHead = NULL;
int nextBatchId = 1;
Transaction history[MAX_STACK];
int top = -1;
Donor *donorHead = NULL;
int nextDonorId = 1001;
HNode *htab[HASH_SIZE];
TNode *root = NULL;
Queue reqQueue = {NULL, NULL, 0};
Request *heap[MAX_REQ];
int heapN = 0;
Request *allHead = NULL, *allTail = NULL;
int nextReqId = 1, nextSeq = 1;

void insertBatch(Batch *b) {
    Batch **p = &batchHead;
    while (*p && (*p)->days <= b->days) p = &(*p)->next;
    b->next = *p; *p = b;
}

int addBatch(int group, int units, int days) {
    Batch *b = malloc(sizeof(Batch));
    if (!b) return -1;
    b->id = nextBatchId++; b->group = group; b->units = units; b->days = days;
    insertBatch(b);
    stock[group] += units; totalDonated += units;
    return b->id;
}

void freeBatchList(Batch *b) {
    while (b) { Batch *t = b; b = b->next; free(t); }
}

Batch *issueUnits(int group, int units) {
    Batch *used = NULL, *tail = NULL, **p = &batchHead;
    while (*p && units > 0) {
        Batch *b = *p;
        if (b->group != group) { p = &b->next; continue; }
        int take = b->units < units ? b->units : units;
        Batch *c = malloc(sizeof(Batch));
        if (!c) break;
        *c = *b; c->units = take; c->next = NULL;
        if (tail) tail->next = c; else used = c;
        tail = c;
        b->units -= take; units -= take; stock[group] -= take;
        if (b->units == 0) { *p = b->next; free(b); }
        else p = &b->next;
    }
    return used;
}

void push(char type, int group, int units, int batchId, Batch *used) {
    if (top == MAX_STACK - 1) {
        freeBatchList(history[0].used);
        memmove(&history[0], &history[1], sizeof(Transaction) * (MAX_STACK - 1));
        top--;
    }
    history[++top] = (Transaction){type, group, units, batchId, currentDay, used};
}

int pop(Transaction *t) {
    if (top < 0) return 0;
    *t = history[top--];
    return 1;
}

void undoLast(void) {
    Transaction t;
    if (!pop(&t)) { printf("Nothing to undo.\n"); return; }
    if (t.type == 'D') {
        Batch *b = batchHead, **p = &batchHead;
        while (b && b->id != t.batchId) { p = &b->next; b = b->next; }
        if (!b || b->units < t.units) {
            printf("Cannot undo: units already issued or expired.\n");
            history[++top] = t;
            return;
        }
        b->units -= t.units; stock[t.group] -= t.units; totalDonated -= t.units;
        if (b->units == 0) { *p = b->next; free(b); }
        printf("Undone donation of %d unit(s) of %s.\n", t.units, GROUPS[t.group]);
    } else {
        int age = currentDay - t.day;
        Batch *c;
        while (t.used) {
            c = t.used; t.used = c->next; c->next = NULL;
            c->days -= age;
            if (c->days <= 0) { totalWasted += c->units; free(c); continue; }
            Batch *e = batchHead;
            while (e && e->id != c->id) e = e->next;
            if (e) { e->units += c->units; free(c); }
            else insertBatch(c);
        }
        stock[t.group] = 0;
        for (c = batchHead; c; c = c->next) if (c->group == t.group) stock[t.group] += c->units;
        totalIssued -= t.units;
        printf("Undone issue of %d unit(s) of %s.\n", t.units, GROUPS[t.group]);
    }
    saveState();
}

void showHistory(void) {
    if (top < 0) { printf("No transactions yet.\n"); return; }
    for (int i = top; i >= 0; i--)
        printf("%-8s %-4s %d unit(s)  (day %d)\n", history[i].type == 'D' ? "DONATE" : "ISSUE",
               GROUPS[history[i].group], history[i].units, history[i].day);
}

void hashInsert(Donor *d) {
    HNode *n = malloc(sizeof(HNode));
    if (!n) return;
    n->d = d; n->next = htab[d->id % HASH_SIZE]; htab[d->id % HASH_SIZE] = n;
}

Donor *hashFind(int id) {
    for (HNode *n = htab[id % HASH_SIZE]; n; n = n->next) if (n->d->id == id) return n->d;
    return NULL;
}

void hashRemove(int id) {
    HNode **p = &htab[id % HASH_SIZE];
    while (*p && (*p)->d->id != id) p = &(*p)->next;
    if (*p) { HNode *t = *p; *p = t->next; free(t); }
}

static int keyCmp(int g1, int id1, int g2, int id2) {
    if (g1 != g2) return g1 < g2 ? -1 : 1;
    return id1 < id2 ? -1 : (id1 > id2);
}

TNode *bstInsert(TNode *t, Donor *d) {
    if (!t) { t = malloc(sizeof(TNode)); if (!t) return NULL; t->d = d; t->l = t->r = NULL; return t; }
    if (keyCmp(d->group, d->id, t->d->group, t->d->id) < 0) t->l = bstInsert(t->l, d);
    else t->r = bstInsert(t->r, d);
    return t;
}

TNode *bstDelete(TNode *t, int g, int id) {
    if (!t) return NULL;
    int c = keyCmp(g, id, t->d->group, t->d->id);
    if (c < 0) t->l = bstDelete(t->l, g, id);
    else if (c > 0) t->r = bstDelete(t->r, g, id);
    else {
        if (!t->l) { TNode *r = t->r; free(t); return r; }
        if (!t->r) { TNode *l = t->l; free(t); return l; }
        TNode *s = t->r; while (s->l) s = s->l;
        t->d = s->d; t->r = bstDelete(t->r, s->d->group, s->d->id);
    }
    return t;
}

int bstSearch(TNode *t, int g, int loc, int av) {
    if (!t) return 0;
    int n = 0;
    if (g <= t->d->group) n += bstSearch(t->l, g, loc, av);
    if (t->d->group == g && (loc < 0 || t->d->loc == loc) && (av < 0 || t->d->available == av)) { printDonorRow(t->d); n++; }
    if (g >= t->d->group) n += bstSearch(t->r, g, loc, av);
    return n;
}

void freeTree(TNode *t) { if (t) { freeTree(t->l); freeTree(t->r); free(t); } }

void enqueue(Request *r) {
    r->next = NULL;
    if (!reqQueue.rear) reqQueue.front = reqQueue.rear = r;
    else { reqQueue.rear->next = r; reqQueue.rear = r; }
    reqQueue.count++;
}

void dequeueFront(void) {
    Request *r = reqQueue.front;
    if (!r) return;
    reqQueue.front = r->next;
    if (!reqQueue.front) reqQueue.rear = NULL;
    reqQueue.count--;
}

int queueRemove(Request *target) {
    Request *cur = reqQueue.front, *prev = NULL;
    while (cur && cur != target) { prev = cur; cur = cur->next; }
    if (!cur) return 0;
    if (prev) prev->next = cur->next; else reqQueue.front = cur->next;
    if (cur == reqQueue.rear) reqQueue.rear = prev;
    reqQueue.count--;
    return 1;
}

int before(Request *a, Request *b) {
    return a->severity < b->severity || (a->severity == b->severity && a->seq < b->seq);
}

static void siftUp(int i) {
    while (i > 0 && before(heap[i], heap[(i - 1) / 2])) {
        Request *t = heap[i]; heap[i] = heap[(i - 1) / 2]; heap[(i - 1) / 2] = t;
        i = (i - 1) / 2;
    }
}

static void siftDown(int i) {
    for (;;) {
        int l = 2 * i + 1, r = l + 1, m = i;
        if (l < heapN && before(heap[l], heap[m])) m = l;
        if (r < heapN && before(heap[r], heap[m])) m = r;
        if (m == i) return;
        Request *t = heap[i]; heap[i] = heap[m]; heap[m] = t;
        i = m;
    }
}

int heapPush(Request *r) {
    if (heapN == MAX_REQ) return 0;
    heap[heapN] = r; siftUp(heapN++);
    return 1;
}

void heapRemoveAt(int i) {
    heap[i] = heap[--heapN];
    if (i < heapN) { siftDown(i); siftUp(i); }
}

int canDonate(int donor, int recipient) {
    const char *d = GROUPS[donor], *r = GROUPS[recipient];
    int dRh = d[strlen(d) - 1] == '+', rRh = r[strlen(r) - 1] == '+';
    if (dRh && !rRh) return 0;
    if (strchr(d, 'A') && !strchr(r, 'A')) return 0;
    if (strchr(d, 'B') && !strchr(r, 'B')) return 0;
    return 1;
}

void freeAll(void) {
    while (donorHead) { Donor *t = donorHead; donorHead = t->next; free(t); }
    for (int i = 0; i < HASH_SIZE; i++) while (htab[i]) { HNode *t = htab[i]; htab[i] = t->next; free(t); }
    freeTree(root);
    while (allHead) { Request *t = allHead; allHead = t->nextAll; free(t); }
    freeBatchList(batchHead);
    for (int i = 0; i <= top; i++) freeBatchList(history[i].used);
}
