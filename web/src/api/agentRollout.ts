// G20: the update of the agents of all servers to the agent version of the panel, in stages
// (AgentRolloutController). The page "Images and updates" loads it when it opens, so it is not
// in the state of the store.

import * as live from "./live";
import { ApiError } from "./store";
import type { ServerState } from "./types";

/**
 * "updating": the job UpdateAgent runs. "waiting": the job is complete, and the panel waits for
 * the report of the new agent (10 minutes at most). "skipped": the server is not in the panel
 * now, or is lost. A skipped server does not pause the update.
 */
export type AgentRolloutServerState = "pending" | "updating" | "waiting" | "done" | "failed" | "skipped";

export interface AgentRolloutServer {
  id: string;
  name: string;
  /** The agent version of the server at the start of the update. */
  fromVersion: string;
  state: AgentRolloutServerState;
  /** The job UpdateAgent of the server, or null. */
  jobId: string | null;
  /** Why the update of the server failed, or why the update skipped it, or null. */
  error: string | null;
}

export interface AgentRolloutStage {
  /** For example "Canary" or "10%". */
  name: string;
  /** The number of servers that have the new agent, or failed, at the end of the stage. */
  servers: number;
  state: "done" | "in_progress" | "waiting";
}

export interface AgentRollout {
  id: string;
  /** The agent version that each server gets. */
  toVersion: string;
  /** A failure changes "running" to "paused". */
  state: "running" | "paused" | "done" | "stopped";
  stages: AgentRolloutStage[];
  /** The servers in the order of the update. */
  servers: AgentRolloutServer[];
  updated: number;
  failed: number;
  startedAt: string;
  finishedAt: string | null;
}

/** A server apart from the panel server with an older agent. */
export interface OutdatedServer {
  id: string;
  name: string;
  agentVersion: string;
  state: ServerState;
  /** False when the server is not healthy or degraded. An update of the agents does not include it. */
  inRollout: boolean;
}

export interface AgentRolloutState {
  /** The agent version of the panel, for example "0.5.0". Each agent gets this version. */
  version: string;
  /** The first server updates first. */
  outdated: OutdatedServer[];
  /** The last update of the agents, also when it ended, or null. */
  rollout: AgentRollout | null;
  /** Why an update cannot start now, or null. */
  blocked: string | null;
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const change = (path: string) => call(() => live.request<{ rollout: AgentRollout }>("POST", path)).then((r) => r.rollout);

/** Reads the servers with an older agent and the last update of the agents. */
export const readAgentRollout = () => call(() => live.request<AgentRolloutState>("GET", "/agent-rollout"));

/** Starts the update of the agents to the agent version of the panel. */
export const startAgentRollout = () => change("/agent-rollout");

/** The servers that update now complete their update. The next servers do not start. */
export const pauseAgentRollout = () => change("/agent-rollout/pause");

/** Continues a paused update. The servers that failed get the update again. */
export const resumeAgentRollout = () => change("/agent-rollout/resume");

/** Ends the update. The servers that update now complete their update. */
export const stopAgentRollout = () => change("/agent-rollout/stop");
