#ifndef BLOODBANK_H
#define BLOODBANK_H

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <ctype.h>

#define NUM_GROUPS  8
#define NUM_LOC     10
#define LOW_STOCK   5
#define SHELF_LIFE  35
#define SOON_DAYS   5
#define MAX_STACK   100
#define MAX_REQ     200
#define NAME_LEN    50
#define HASH_SIZE   31
#define INF         1000000
#define ADMIN_PASS  "admin123"
#define DATA_FILE   "data/bloodbank_db.dat"

typedef struct Batch {
    int id, group, units, days;
    struct Batch *next;
} Batch;

typedef struct {
    char type;
    int group, units, batchId, day;
    Batch *used;
} Transaction;

typedef struct Donor {
    int id;
    char name[NAME_LEN];
    int age, group, loc;
    char phone[15];
    int available, approved, donations, lastDay;
    struct Donor *next;
} Donor;

typedef struct HNode { Donor *d; struct HNode *next; } HNode;
typedef struct TNode { Donor *d; struct TNode *l, *r; } TNode;

typedef struct Request {
    int id;
    char patient[NAME_LEN];
    int group, units, loc, severity, status, seq;
    struct Request *next, *nextAll;
} Request;

typedef struct { Request *front, *rear; int count; } Queue;

extern const char *GROUPS[NUM_GROUPS];
extern const char *LOC[NUM_LOC];
extern int stock[NUM_GROUPS];
extern int adj[NUM_LOC][NUM_LOC];
extern int currentDay, totalDonated, totalIssued, totalWasted, totalServed;
extern Batch *batchHead;
extern Donor *donorHead;
extern TNode *root;
extern Queue reqQueue;
extern Request *heap[MAX_REQ];
extern int heapN;
extern Request *allHead, *allTail;
extern int nextBatchId, nextDonorId, nextReqId, nextSeq;

void insertBatch(Batch *b);
int addBatch(int group, int units, int days);
void freeBatchList(Batch *b);
Batch *issueUnits(int group, int units);
void push(char type, int group, int units, int batchId, Batch *used);
int pop(Transaction *t);
void undoLast(void);
void showHistory(void);
void hashInsert(Donor *d);
Donor *hashFind(int id);
void hashRemove(int id);
TNode *bstInsert(TNode *t, Donor *d);
TNode *bstDelete(TNode *t, int g, int id);
int bstSearch(TNode *t, int g, int loc, int av);
void freeTree(TNode *t);
void enqueue(Request *r);
void dequeueFront(void);
int queueRemove(Request *target);
int before(Request *a, Request *b);
int heapPush(Request *r);
void heapRemoveAt(int i);
int canDonate(int donor, int recipient);
void freeAll(void);

void initGraph(void);
void dijkstra(int src, int dist[], int par[]);
int eligible(Donor *d, int group);
int findNearest(int src, int group, int k);
void finderMenu(void);
void bfsDiscover(void);
void dfsTraverse(void);
void displayGraph(void);

void saveState(void);
int loadState(void);
void exportJsonForWeb(void);

void readLine(const char *prompt, char *buf, int size);
int readInt(const char *prompt);
int readGroup(void);
int readLoc(void);
void listLocations(void);
void printDonorRow(Donor *p);
void donorHeader(void);

#endif
