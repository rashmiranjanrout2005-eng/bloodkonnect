#include "bloodbank.h"

void readLine(const char *prompt, char *buf, int size) {
    printf("%s", prompt);
    if (!fgets(buf, size, stdin)) { buf[0] = '\0'; return; }
    buf[strcspn(buf, "\n")] = '\0';
}

int readInt(const char *prompt) {
    char buf[32]; readLine(prompt, buf, sizeof buf); return atoi(buf);
}

static int groupIndex(const char *s) {
    char tmp[8]; int i;
    for (i = 0; s[i] && i < 7; i++) tmp[i] = toupper((unsigned char)s[i]);
    tmp[i] = '\0';
    for (i = 0; i < NUM_GROUPS; i++) if (strcmp(tmp, GROUPS[i]) == 0) return i;
    return -1;
}

int readGroup(void) {
    char buf[8]; readLine("Blood group (A+, A-, B+, B-, AB+, AB-, O+, O-): ", buf, sizeof buf);
    int g = groupIndex(buf); if (g < 0) printf("Invalid blood group.\n"); return g;
}

void listLocations(void) {
    for (int i = 0; i < NUM_LOC; i += 2)
        printf("  %d %-16s  %d %-16s\n", i, LOC[i], i + 1, LOC[i + 1]);
}

int readLoc(void) {
    listLocations();
    int l = readInt("Location number (0-9): ");
    if (l < 0 || l >= NUM_LOC) { printf("Invalid location.\n"); return -1; }
    return l;
}

void printDonorRow(Donor *p) {
    printf("%-5d %-18s %-3d %-4s %-16s %-5s %-8s %s\n", p->id, p->name, p->age, GROUPS[p->group],
           LOC[p->loc], p->available ? "Yes" : "No", p->approved ? "Approved" : "Pending", p->phone);
}

void donorHeader(void) {
    printf("\n%-5s %-18s %-3s %-4s %-16s %-5s %-8s %s\n", "ID", "Name", "Age", "Grp", "Location", "Avail", "Status", "Phone");
}

static void approveDonor(Donor *d) {
    int bid = addBatch(d->group, 1, SHELF_LIFE);
    d->approved = 1; d->donations++; d->lastDay = currentDay;
    if (bid >= 0) push('D', d->group, 1, bid, NULL);
}

static Donor *createDonor(const char *name, int age, int group, int loc, const char *phone, int approved) {
    Donor *d = calloc(1, sizeof(Donor)), *p;
    if (!d) return NULL;
    d->id = nextDonorId++;
    strncpy(d->name, name, NAME_LEN - 1);
    strncpy(d->phone, phone, sizeof d->phone - 1);
    d->age = age; d->group = group; d->loc = loc; d->available = 1; d->lastDay = -1;
    if (!donorHead) donorHead = d; else { for (p = donorHead; p->next; p = p->next); p->next = d; }
    hashInsert(d); root = bstInsert(root, d);
    if (approved) approveDonor(d);
    return d;
}

static void registerDonor(int byAdmin) {
    char name[NAME_LEN], phone[15];
    readLine("Donor name: ", name, NAME_LEN); if (!name[0]) return;
    int age = readInt("Age: "); if (age < 18 || age > 65) return;
    int g = readGroup(); if (g < 0) return;
    readLine("Phone: ", phone, sizeof phone);
    int loc = readLoc(); if (loc < 0) return;
    Donor *d = createDonor(name, age, g, loc, phone, byAdmin);
    if (d) { saveState(); printf("Registered ID=%d.\n", d->id); }
}

static void loadDemo(void) {
    createDonor("Amit Kumar", 25, 6, 2, "9876500001", 1);
    createDonor("Priya Nair", 29, 7, 4, "9876500002", 1);
    createDonor("Rahul Verma", 34, 0, 3, "9876500003", 1);
    createDonor("Sneha Das", 22, 6, 6, "9876500004", 1);
    createDonor("Karan Mehta", 41, 2, 8, "9876500005", 1);
    createDonor("Divya Rao", 27, 4, 5, "9876500006", 1);
    createDonor("Manoj Singh", 38, 7, 9, "9876500007", 1);
    createDonor("Neha Patel", 31, 3, 7, "9876500008", 1);
    saveState();
    printf("Demo data loaded and persisted.\n");
}

static void displayStock(void) {
    int total = 0;
    for (int i = 0; i < NUM_GROUPS; i++) {
        printf("%-4s : %3d unit(s) %s\n", GROUPS[i], stock[i], stock[i] < LOW_STOCK ? "<-- LOW" : "");
        total += stock[i];
    }
    printf("Total: %d unit(s)\n", total);
}

static void advanceDays(void) {
    int n = readInt("Days to advance: "), wasted = 0;
    Batch **p = &batchHead;
    if (n <= 0) return;
    currentDay += n;
    while (*p) {
        (*p)->days -= n;
        if ((*p)->days <= 0) { Batch *b = *p; *p = b->next; stock[b->group] -= b->units; wasted += b->units; free(b); }
        else p = &(*p)->next;
    }
    totalWasted += wasted; saveState();
    printf("Day %d. Expired %d unit(s).\n", currentDay, wasted);
}

static void raiseRequest(int emergency) {
    Request *r = calloc(1, sizeof(Request));
    if (!r) return;
    readLine("Patient name: ", r->patient, NAME_LEN);
    r->group = readGroup(); if (r->group < 0) { free(r); return; }
    r->units = readInt("Units: ");
    r->loc = readLoc(); if (r->loc < 0) { free(r); return; }
    if (emergency) { r->severity = readInt("Severity (1-3): "); heapPush(r); }
    else enqueue(r);
    r->id = nextReqId++; r->seq = nextSeq++;
    if (allTail) allTail->nextAll = r; else allHead = r; allTail = r;
    printf("Request #%d added.\n", r->id);
}

static void processRequest(void) {
    Request *r = heapN ? heap[0] : reqQueue.front;
    if (!r) { printf("No pending requests.\n"); return; }
    int g = r->group, ok = stock[g] >= r->units;
    if (!ok && r->severity > 0)
        for (int i = 0; i < NUM_GROUPS; i++)
            if (i != r->group && canDonate(i, r->group) && stock[i] >= r->units) { g = i; ok = 1; break; }
    if (!ok) {
        printf("Shortage for #%d. Running Dijkstra...\n", r->id);
        if (r->severity > 0) findNearest(r->loc, r->group, 3);
        return;
    }
    Batch *used = issueUnits(g, r->units);
    push('I', g, r->units, 0, used);
    totalIssued += r->units; totalServed++; r->status = 1;
    if (r->severity > 0) heapRemoveAt(0); else dequeueFront();
    saveState();
    printf("Issued %d unit(s) of %s to %s.\n", r->units, GROUPS[g], r->patient);
}

static void adminMenu(void) {
    int c;
    do {
        printf("\n1.Reg Donor  2.Donors  3.Stock  4.Advance Days  5.Process Req  6.Dijkstra  7.Undo  0.Logout\nChoice: ");
        c = readInt("");
        switch (c) {
            case 1: registerDonor(1); break;
            case 2: { donorHeader(); for (Donor *p = donorHead; p; p = p->next) printDonorRow(p); break; }
            case 3: displayStock(); break;
            case 4: advanceDays(); break;
            case 5: processRequest(); break;
            case 6: finderMenu(); break;
            case 7: undoLast(); break;
        }
    } while (c != 0);
}

int main(void) {
    int ch;
    initGraph(); loadState();
    printf("BloodConnect Pro Modular C Engine (v2.5)\n");
    do {
        printf("\n1.Admin  2.Emergency Req  3.Normal Req  4.Load Demo  0.Exit\nChoice: ");
        ch = readInt("");
        switch (ch) {
            case 1: { char pw[32]; readLine("Password: ", pw, 32); if (!strcmp(pw, ADMIN_PASS)) adminMenu(); break; }
            case 2: raiseRequest(1); break;
            case 3: raiseRequest(0); break;
            case 4: loadDemo(); break;
            case 0: saveState(); break;
        }
    } while (ch != 0);
    freeAll();
    return 0;
}
