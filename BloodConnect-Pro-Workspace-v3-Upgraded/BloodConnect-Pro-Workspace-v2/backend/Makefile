CC = gcc
CFLAGS = -Wall -Wextra -O2 -Iinclude
SRC = src/main.c src/dsa_core.c src/graph_algo.c src/storage.c
TARGET = build/bloodconnect_engine

all: $(TARGET)

$(TARGET): $(SRC)
	@mkdir -p build data
	$(CC) $(CFLAGS) $(SRC) -o $(TARGET)
