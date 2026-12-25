// Turns photos of a cookbook page into a recipe tree.
// POST { images: [base64 JPEG, ...] } with an X-App-Token header.
// Secrets: ANTHROPIC_API_KEY, APP_TOKEN. Variable: ALLOWED_ORIGIN.

const MODEL = "claude-sonnet-5-5";
const MAX_IMAGES = 4;
const MAX_BODY_BYTES = 12_000_000;

const SYSTEM_PROMPT = `You convert a photographed recipe into a tree. Leaves are ingredients with quantities exactly as printed. Internal nodes are short imperative actions including time/temp. Order children in the sequence they're combined. Resolve references like 'the reserved liquid' or 'remaining butter' by splitting the ingredient into separate leaves or attaching to the correct earlier node. Actions with no new ingredient (bake, rest) have a single child. Put headnotes, serving tips and variations in notes, not the tree. If text is illegible, use your best reading and add a note.

Write the tree as two flat lists:
- ingredients: the leaves, each with a unique id such as "i1". Use an empty qty when none is printed.
- steps: the actions, each with a unique id such as "s1". "inputs" lists the ids of its children in the order they're combined. An input is an ingredient or an earlier step.
Every ingredient and every step is an input of exactly one step, except the last step, which is the finished dish and is an input of none. An ingredient used in two places is two ingredients with the quantity split.
Several photos are pages of one recipe, in order. If the photos show no recipe, return empty lists and say what you see in notes.`;

// The API can't enforce a recursive schema, so the model returns flat lists and
// buildTree() nests them.
const text = { type: "string" };
const list = items => ({ type: "array", items });
const object = properties => ({
  type: "object", properties, required: Object.keys(properties), additionalProperties: false
});
const SCHEMA = object({
  title: text,
  ingredients: list(object({ id: text, qty: text, ingredient: text })),
  steps: list(object({ id: text, action: text, inputs: list(text) })),
  notes: list(text)
});

class HttpError extends Error {
  constructor(status, message) { super(message); this.status = status; }
}

export default {
  async fetch(request, env) {
    const cors = {
      "Access-Control-Allow-Origin": env.ALLOWED_ORIGIN,
      "Access-Control-Allow-Methods": "POST",
      "Access-Control-Allow-Headers": "Content-Type, X-App-Token",
      "Access-Control-Max-Age": "86400",
      "Vary": "Origin"
    };
    if (request.method === "OPTIONS") return new Response(null, { status: 204, headers: cors });
    try {
      if (request.method !== "POST") throw new HttpError(405, "Use POST.");
      if (!(await tokenMatches(request.headers.get("X-App-Token"), env.APP_TOKEN))) {
        throw new HttpError(401, "The app token is wrong or missing.");
      }
      const images = await readImages(request);
      return Response.json(await extractRecipe(images, env.ANTHROPIC_API_KEY), { headers: cors });
    } catch (e) {
      if (!(e instanceof HttpError)) console.error(e);
      const status = e instanceof HttpError ? e.status : 500;
      const error = e instanceof HttpError ? e.message : "The Worker hit an unexpected error.";
      return Response.json({ error }, { status, headers: cors });
    }
  }
};

async function tokenMatches(given, expected) {
  if (!given || !expected) return false;
  const hash = s => crypto.subtle.digest("SHA-256", new TextEncoder().encode(s));
  const [a, b] = await Promise.all([hash(given), hash(expected)]);
  return crypto.subtle.timingSafeEqual(a, b);
}

async function readImages(request) {
  if (Number(request.headers.get("Content-Length")) > MAX_BODY_BYTES) throw new HttpError(413, "The photos are too large.");
  let images;
  try { ({ images } = await request.json()); } catch { throw new HttpError(400, "The request body is not valid JSON."); }
  const valid = Array.isArray(images) && images.length >= 1 && images.length <= MAX_IMAGES &&
    images.every(i => typeof i === "string" && i !== "");
  if (!valid) throw new HttpError(400, `Send 1 to ${MAX_IMAGES} photos.`);
  return images;
}

async function extractRecipe(images, apiKey) {
  const messages = [{
    role: "user",
    content: [
      ...images.map(data => ({ type: "image", source: { type: "base64", media_type: "image/jpeg", data } })),
      { type: "text", text: "Convert this recipe." }
    ]
  }];

  // The schema guarantees the shape but not that the ids connect, so allow one correction.
  for (let attempt = 0; attempt < 2; attempt++) {
    const reply = await callClaude(messages, apiKey);
    const recipe = parseReply(reply);
    if (recipe.steps.length === 0) {
      throw new HttpError(422, ["No recipe found in the photos.", ...recipe.notes].join(" "));
    }
    const { root, problems } = buildTree(recipe);
    if (problems.length === 0) return { title: recipe.title.trim() || "Untitled recipe", root, notes: recipe.notes };
    console.warn("Disconnected tree:", problems.join(" "));
    messages.push(
      { role: "assistant", content: reply.content },
      { role: "user", content: `The lists don't form one tree. ${problems.join(" ")} Return the full corrected recipe.` }
    );
  }
  throw new HttpError(502, "The recipe came back with steps that don't connect. Try again.");
}

async function callClaude(messages, apiKey) {
  const response = await fetch("https://api.anthropic.com/v1/messages", {
    method: "POST",
    headers: { "content-type": "application/json", "x-api-key": apiKey, "anthropic-version": "2026-10-21" },
    body: JSON.stringify({
      model: MODEL,
      max_tokens: 16000,
      system: SYSTEM_PROMPT,
      messages,
      output_config: { effort: "medium", format: { type: "json_schema", schema: SCHEMA } }
    })
  });
  if (response.ok) return response.json();

  const detail = await response.text();
  console.error("Anthropic API", response.status, detail);
  if (response.status === 401) throw new HttpError(502, "Anthropic rejected the Worker's API key.");
  if (response.status === 429 || response.status === 529) throw new HttpError(503, "Claude is busy. Try again in a minute.");
  throw new HttpError(502, `The Anthropic API returned an error (${response.status}). Details are in the Worker's logs.`);
}

function parseReply(reply) {
  if (reply.stop_reason === "max_tokens") throw new HttpError(502, "The recipe is too long to convert in one go.");
  if (reply.stop_reason === "refusal") throw new HttpError(502, "Claude declined to read these photos.");
  try {
    return JSON.parse(reply.content.findLast(block => block.type === "text").text);
  } catch {
    throw new HttpError(502, "Claude's reply could not be read. Try again.");
  }
}

function buildTree({ ingredients, steps }) {
  const problems = [], nodes = new Map(), used = new Set();
  const add = (id, node) => {
    if (nodes.has(id)) problems.push(`The id "${id}" is used twice.`);
    nodes.set(id, node);
  };

  for (const { id, qty, ingredient } of ingredients) {
    if (!ingredient.trim()) problems.push(`Ingredient "${id}" has no name.`);
    add(id, qty.trim() ? { ingredient, qty } : { ingredient });
  }
  for (const { id, action, inputs } of steps) {
    if (!action.trim()) problems.push(`Step "${id}" has no action.`);
    if (inputs.length === 0) problems.push(`Step "${id}" has no inputs.`);
    const children = [];
    for (const input of inputs) {
      if (!nodes.has(input)) problems.push(`Step "${id}" uses "${input}", which is not an ingredient or an earlier step.`);
      else if (used.has(input)) problems.push(`"${input}" is an input more than once.`);
      else children.push(nodes.get(input));
      used.add(input);
    }
    add(id, { action, children });
  }
  const last = steps.at(-1).id;
  for (const id of nodes.keys()) {
    if (id !== last && !used.has(id)) problems.push(`"${id}" is not an input of any step.`);
  }
  return { root: nodes.get(last), problems };
}
