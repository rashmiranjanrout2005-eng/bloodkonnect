#include "bloodbank.h"

void saveState(void) {
    FILE *fp = fopen(DATA_FILE, "w");
    if (!fp) return;
    fprintf(fp, "META %d %d %d %d %d %d %d %d\n",
            currentDay, totalDonated, totalIssued, totalWasted, totalServed,
            nextDonorId, nextBatchId, nextReqId);
    for (Donor *d = donorHead; d; d = d->next)
        fprintf(fp, "DONOR %d|%s|%d|%d|%d|%s|%d|%d|%d|%d\n",
                d->id, d->name, d->age, d->group, d->loc, d->phone,
                d->available, d->approved, d->donations, d->lastDay);
    for (Batch *b = batchHead; b; b = b->next)
        fprintf(fp, "BATCH %d %d %d %d\n", b->id, b->group, b->units, b->days);
    fclose(fp);
    exportJsonForWeb();
}

int loadState(void) {
    FILE *fp = fopen(DATA_FILE, "r");
    if (!fp) return 0;
    char line[256];
    while (fgets(line, sizeof(line), fp)) {
        if (strncmp(line, "META ", 5) == 0) {
            sscanf(line + 5, "%d %d %d %d %d %d %d %d",
                   &currentDay, &totalDonated, &totalIssued, &totalWasted, &totalServed,
                   &nextDonorId, &nextBatchId, &nextReqId);
        } else if (strncmp(line, "DONOR ", 6) == 0) {
            Donor *d = calloc(1, sizeof(Donor)), *p;
            char *tok = strtok(line + 6, "|\n"); if (tok) d->id = atoi(tok);
            tok = strtok(NULL, "|\n"); if (tok) strncpy(d->name, tok, NAME_LEN - 1);
            tok = strtok(NULL, "|\n"); if (tok) d->age = atoi(tok);
            tok = strtok(NULL, "|\n"); if (tok) d->group = atoi(tok);
            tok = strtok(NULL, "|\n"); if (tok) d->loc = atoi(tok);
            tok = strtok(NULL, "|\n"); if (tok) strncpy(d->phone, tok, 14);
            tok = strtok(NULL, "|\n"); if (tok) d->available = atoi(tok);
            tok = strtok(NULL, "|\n"); if (tok) d->approved = atoi(tok);
            tok = strtok(NULL, "|\n"); if (tok) d->donations = atoi(tok);
            tok = strtok(NULL, "|\n"); if (tok) d->lastDay = atoi(tok);
            if (!donorHead) donorHead = d;
            else { for (p = donorHead; p->next; p = p->next); p->next = d; }
            hashInsert(d); root = bstInsert(root, d);
        } else if (strncmp(line, "BATCH ", 6) == 0) {
            Batch *b = malloc(sizeof(Batch));
            sscanf(line + 6, "%d %d %d %d", &b->id, &b->group, &b->units, &b->days);
            insertBatch(b); stock[b->group] += b->units;
        }
    }
    fclose(fp);
    return 1;
}

void exportJsonForWeb(void) {
    FILE *fp = fopen("data/live_state.json", "w");
    if (!fp) return;
    fprintf(fp, "{\n  \"day\": %d,\n  \"stock\": [", currentDay);
    for (int i = 0; i < NUM_GROUPS; i++) fprintf(fp, "%d%s", stock[i], i < NUM_GROUPS - 1 ? ", " : "");
    fprintf(fp, "],\n  \"donors\": [\n");
    for (Donor *d = donorHead; d; d = d->next) {
        fprintf(fp, "    {\"id\": %d, \"name\": \"%s\", \"group\": %d, \"loc\": %d, \"phone\": \"%s\"}%s\n",
                d->id, d->name, d->group, d->loc, d->phone, d->next ? "," : "");
    }
    fprintf(fp, "  ]\n}\n");
    fclose(fp);
}
